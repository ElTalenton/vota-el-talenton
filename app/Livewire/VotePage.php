<?php

namespace App\Livewire;

use App\Enums\VotingWindowStatus;
use App\Models\Project;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Casting\CastVote;
use App\Voting\Casting\CastVoteStatus;
use App\Voting\Context\RouteVotingContext;
use App\Voting\Context\VotingContext;
use App\Voting\Identity\EmailNormalizer;
use App\Voting\Verification\NeutralVerificationControls;
use App\Voting\Verification\NeutralVerificationState;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\RequestVerificationStatus;
use App\Voting\Verification\VerifyVotingCode;
use App\Voting\Verification\VerifyVotingStatus;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

class VotePage extends Component
{
    private const FLOW_VERSION = 2;

    private const RESEND_ACCEPTED_MESSAGE = 'Solicitud recibida. Revisa tu correo y, si te llega un código nuevo, utiliza el más reciente.';

    private const RESEND_RATE_LIMITED_MESSAGE = 'Has realizado demasiadas solicitudes. Espera unos minutos antes de continuar.';

    #[Url(as: 'proyecto', history: true)]
    public ?string $proyecto = null;

    public string $screen = 'selection';

    public ?string $selectedProjectSlug = null;

    public string $email = '';

    public string $code = '';

    public ?string $maskedEmail = null;

    public ?string $selectionMessage = null;

    public ?string $statusMessage = null;

    public ?int $resendRetryAfterSeconds = null;

    #[Locked]
    public string $votingContext = VotingContext::REAL;

    private bool $reconcilingProyecto = false;

    public function mount(RouteVotingContext $contextResolver): void
    {
        $this->votingContext = $contextResolver->current()->key;

        if ($this->restoreTerminalVote()) {
            return;
        }

        $this->reconcileProjectFromUrl(announceScreen: false);

        if ($this->flowIsVerified() && $this->hasCurrentPublishedProject()) {
            $this->screen = 'review';
        }
    }

    public function hydrate(): void
    {
        if ($this->restoreTerminalVote()) {
            return;
        }

        if ($this->selectedProjectSlug !== null && ! $this->selectedProject() instanceof Project) {
            $this->returnToSelectionWithMissingProjectMessage();

            return;
        }

        if (in_array($this->screen, ['code', 'review'], true) && ! $this->hasUsableSessionFlow() && ! $this->hasDecoyFlow()) {
            $this->returnToEmailWithSessionMessage();
        }
    }

    public function updatedProyecto(): void
    {
        if ($this->restoreTerminalVote()) {
            return;
        }

        $this->reconcileProjectFromUrl();
    }

    public function continueWithProject(): void
    {
        if ($this->restoreTerminalVote()) {
            return;
        }

        try {
            $this->validate([
                'selectedProjectSlug' => ['required', 'string'],
            ], [
                'selectedProjectSlug.required' => 'Elige una candidatura para continuar.',
            ]);
        } catch (ValidationException $exception) {
            $this->focusField('vote-projects');

            throw $exception;
        }

        $this->selectProject((string) $this->selectedProjectSlug);
    }

    public function selectProject(string $slug): void
    {
        if ($this->restoreTerminalVote()) {
            return;
        }

        $project = $this->findPublishedProject($slug);

        if (! $project instanceof Project) {
            $this->returnToSelectionWithMissingProjectMessage();

            return;
        }

        $this->activateProject($project, syncUrl: true);
    }

    public function changeProject(): void
    {
        if ($this->restoreTerminalVote()) {
            return;
        }

        $preserveVerifiedFlow = $this->flowIsVerified();
        $this->resetValidation();

        if (! $preserveVerifiedFlow) {
            $this->abandonFlow();
            $this->maskedEmail = null;
        }

        $this->email = '';
        $this->code = '';
        $this->selectedProjectSlug = null;
        $this->proyecto = null;
        $this->selectionMessage = null;
        $this->statusMessage = null;
        $this->showScreen('selection');
    }

    public function submitEmail(
        RequestVerificationCode $requestCode,
        EmailNormalizer $normalizer,
    ): void {
        abort_if(config('app.vota_results_read_only'), 403);

        if ($this->restoreTerminalVote()) {
            return;
        }

        $window = $this->currentWindow();

        if (! $this->hasCurrentPublishedProject()) {
            return;
        }

        if (! $window instanceof VotingWindow) {
            $this->showWindowUnavailable();

            return;
        }

        if ($this->sessionFlow() !== []) {
            $this->email = '';
            $this->statusMessage = 'Código enviado. Revisa tu correo e introduce las seis cifras.';
            $this->showScreen('code');

            return;
        }

        $this->statusMessage = null;

        try {
            $validated = $this->validate([
                'email' => ['required', 'email:rfc'],
            ], [
                'email.required' => 'Introduce un correo para continuar.',
                'email.email' => 'Introduce un correo con un formato válido.',
            ]);
        } catch (ValidationException $exception) {
            $this->focusField('vote-email');

            throw $exception;
        }

        try {
            $result = $requestCode->execute(
                $window,
                (string) $validated['email'],
            );
        } catch (Throwable) {
            $this->statusMessage = 'No hemos podido enviar el código. Vuelve a intentarlo en unos minutos.';

            return;
        }

        if ($result->status !== RequestVerificationStatus::Accepted) {
            $this->handleRequestStatus($result->status, $result->retryAfterSeconds);

            return;
        }

        try {
            $normalizedEmail = $normalizer->normalize((string) $validated['email']);
        } catch (\InvalidArgumentException) {
            $this->showFieldError('email', 'vote-email', 'Introduce un correo con un formato válido.');

            return;
        }

        if ($result->publicId !== null && $result->flowToken !== null) {
            session()->put($this->context()->flowSessionKey(), [
                'window_id' => $window->id,
                'flow_version' => self::FLOW_VERSION,
                'public_id' => $result->publicId,
                'flow_token' => $result->flowToken,
                'verified' => false,
            ]);
        } else {
            try {
                $neutralCodeHash = $result->neutralCodeHash()
                    ?? throw new \RuntimeException('Neutral verification state unavailable.');
                $neutralState = app(NeutralVerificationControls::class)->create(
                    $window,
                    $neutralCodeHash,
                );
            } catch (Throwable) {
                $this->statusMessage = 'No hemos podido enviar el código. Vuelve a intentarlo en unos minutos.';

                return;
            }
            session()->put($this->context()->flowSessionKey(), [
                'flow_version' => self::FLOW_VERSION,
                'window_id' => $window->id,
                'decoy' => true,
                'decoy_id' => $neutralState->decoyId,
            ]);
        }
        $this->maskedEmail = $this->maskEmail($normalizedEmail);
        $this->email = '';
        $this->code = '';
        $this->resendRetryAfterSeconds = null;
        $this->statusMessage = 'Código enviado. Revisa tu correo e introduce las seis cifras.';
        $this->showScreen('code');
    }

    public function editEmail(): void
    {
        if ($this->restoreTerminalVote()) {
            return;
        }

        $this->abandonFlow();
        $this->resetValidation();
        $this->email = '';
        $this->code = '';
        $this->maskedEmail = null;
        $this->resendRetryAfterSeconds = null;
        $this->statusMessage = null;
        $this->showScreen('email');
    }

    public function resendCode(
        RequestVerificationCode $requestCode,
        NeutralVerificationControls $neutralControls,
    ): void {
        abort_if(config('app.vota_results_read_only'), 403);

        if ($this->restoreTerminalVote()) {
            return;
        }

        $this->resetErrorBag('code');
        $window = $this->currentWindow();
        $flow = $this->sessionFlow();
        $verification = $this->sessionVerification($window, $flow);

        if ($this->hasDecoyFlow()) {
            if (! $window instanceof VotingWindow || $flow['window_id'] !== $window->id) {
                $this->returnToEmailWithSessionMessage();

                return;
            }

            try {
                $result = $neutralControls->resend(
                    $window,
                    (string) $flow['decoy_id'],
                );
            } catch (Throwable) {
                $this->statusMessage = 'No hemos podido enviar otro código. Vuelve a intentarlo en unos minutos.';

                return;
            }

            if ($result->status !== RequestVerificationStatus::Accepted) {
                $this->handleRequestStatus(
                    $result->status instanceof RequestVerificationStatus
                        ? $result->status
                        : RequestVerificationStatus::SessionExpired,
                    $result->retryAfterSeconds,
                );

                return;
            }
            $this->code = '';
            $this->clearResendRateLimit();
            $this->resendRetryAfterSeconds = null;
            $this->statusMessage = self::RESEND_ACCEPTED_MESSAGE;

            return;
        }

        if (! $window instanceof VotingWindow || ! $verification instanceof VoteVerification || $verification->email_encrypted === null) {
            $this->returnToEmailWithSessionMessage();

            return;
        }

        try {
            $result = $requestCode->execute(
                $window,
                $verification->email_encrypted,
                (string) $flow['public_id'],
                (string) $flow['flow_token'],
            );
        } catch (Throwable) {
            $this->statusMessage = 'No hemos podido enviar otro código. Vuelve a intentarlo en unos minutos.';

            return;
        }

        if ($result->status === RequestVerificationStatus::Accepted && $result->publicId !== null) {
            $this->code = '';
            $this->clearResendRateLimit();
            $this->resendRetryAfterSeconds = null;
            $this->statusMessage = self::RESEND_ACCEPTED_MESSAGE;

            return;
        }

        $this->handleRequestStatus($result->status, $result->retryAfterSeconds);
    }

    public function refreshResendAvailability(): void
    {
        if ($this->screen !== 'code') {
            return;
        }

        $flow = $this->sessionFlow();

        if ($flow === []) {
            $this->returnToEmailWithSessionMessage();

            return;
        }

        $rateLimitState = $this->resendRateLimitState($flow);

        if ($rateLimitState['active']) {
            $this->resendRetryAfterSeconds = $rateLimitState['retry_after'];
            $this->statusMessage = self::RESEND_RATE_LIMITED_MESSAGE;

            return;
        }

        if ($this->hasDecoyFlow()) {
            $neutralState = app(NeutralVerificationControls::class)->load((string) $flow['decoy_id']);

            if (! $neutralState instanceof NeutralVerificationState) {
                $this->returnToEmailWithSessionMessage();

                return;
            }
            $remaining = $this->decoyResendRetryAfter($neutralState->requestedAt);
            $this->resendRetryAfterSeconds = max(0, $remaining);

            if ($remaining <= 0) {
                $this->statusMessage = 'Ya puedes solicitar otro código.';
            }

            return;
        }

        $verification = $this->sessionVerification($this->currentWindow(), $flow);

        if (! $verification instanceof VoteVerification) {
            return;
        }

        $availableAt = $verification->last_sent_at->addSeconds(
            (int) config('voting.verification.resend_cooldown_seconds', 60),
        );
        $remaining = (int) ceil(now('UTC')->diffInSeconds($availableAt, false));
        $this->resendRetryAfterSeconds = max(0, $remaining);

        if ($remaining <= 0) {
            $this->statusMessage = 'Ya puedes solicitar otro código.';
        }
    }

    public function submitCode(
        VerifyVotingCode $verifyCode,
        NeutralVerificationControls $neutralControls,
    ): void {
        abort_if(config('app.vota_results_read_only'), 403);

        if ($this->restoreTerminalVote()) {
            return;
        }

        $window = $this->currentWindow();
        $flow = $this->sessionFlow();

        if (! $window instanceof VotingWindow || $flow === []) {
            $this->returnToEmailWithSessionMessage();

            return;
        }

        if (! $this->selectedProject() instanceof Project) {
            $this->returnToSelectionWithMissingProjectMessage();

            return;
        }

        $this->statusMessage = null;

        try {
            $this->validate([
                'code' => ['required', 'regex:/^[0-9]{6}$/'],
            ], [
                'code.required' => 'Introduce las seis cifras para continuar.',
                'code.regex' => 'Escribe exactamente seis cifras.',
            ]);
        } catch (ValidationException $exception) {
            $this->focusField('vote-code');

            throw $exception;
        }

        if ($this->hasDecoyFlow()) {
            $submittedCode = $this->code;
            $this->code = '';

            try {
                $result = $neutralControls->submit(
                    $window,
                    (string) $flow['decoy_id'],
                    $submittedCode,
                );
            } catch (Throwable) {
                $this->statusMessage = 'No hemos podido verificar el código. Vuelve a intentarlo en unos minutos.';

                return;
            }

            if ($result->status === VerifyVotingStatus::RateLimited) {
                $this->showCodeError('Has realizado demasiados intentos. Espera unos minutos antes de continuar.');

                return;
            }

            if ($result->status === VerifyVotingStatus::WindowUnavailable) {
                $this->showWindowUnavailable();

                return;
            }

            if ($result->status === VerifyVotingStatus::SessionExpired) {
                $this->returnToEmailWithSessionMessage();

                return;
            }

            if ($result->status === VerifyVotingStatus::Expired) {
                $this->showCodeError('El código ha caducado. Solicita uno nuevo para continuar.');

                return;
            }

            if ($result->status === VerifyVotingStatus::AttemptsExhausted) {
                $this->showCodeError('Has alcanzado el límite de intentos. Solicita un código nuevo más tarde.');

                return;
            }

            $this->showCodeError('El código no coincide. Revisa las seis cifras.');

            return;
        }

        try {
            $result = $verifyCode->execute(
                $window,
                (string) $flow['public_id'],
                (string) $flow['flow_token'],
                $this->code,
            );
        } catch (Throwable) {
            $this->code = '';
            $this->statusMessage = 'No hemos podido verificar el código. Vuelve a intentarlo en unos minutos.';

            return;
        }
        $this->code = '';

        match ($result->status) {
            VerifyVotingStatus::Verified,
            VerifyVotingStatus::AlreadyVerified => $this->showVerifiedReview($flow),
            VerifyVotingStatus::AlreadyVoted => $this->showAlreadyVoted(),
            VerifyVotingStatus::InvalidCode => $this->showCodeError('El código no coincide. Revisa las seis cifras.'),
            VerifyVotingStatus::Expired => $this->showCodeError('El código ha caducado. Solicita uno nuevo para continuar.'),
            VerifyVotingStatus::AttemptsExhausted => $this->showCodeError('Has alcanzado el límite de intentos. Solicita un código nuevo más tarde.'),
            VerifyVotingStatus::RateLimited => $this->showCodeError('Has realizado demasiados intentos. Espera unos minutos antes de continuar.'),
            VerifyVotingStatus::SessionExpired => $this->returnToEmailWithSessionMessage(),
            VerifyVotingStatus::WindowUnavailable => $this->showWindowUnavailable(),
        };
    }

    public function confirmVote(CastVote $castVote): void
    {
        abort_if(config('app.vota_results_read_only'), 403);

        if ($this->restoreTerminalVote()) {
            return;
        }

        $window = $this->currentWindow();
        $project = $this->selectedProject();
        $flow = $this->sessionFlow();

        if (! $window instanceof VotingWindow) {
            $this->returnToEmailWithSessionMessage();

            return;
        }

        if (! $project instanceof Project) {
            $this->returnToSelectionWithMissingProjectMessage();

            return;
        }

        if (($flow['verified'] ?? false) !== true) {
            $this->statusMessage = 'Solicita y verifica el código antes de confirmar.';
            $this->showScreen('email');

            return;
        }

        try {
            $result = $castVote->execute(
                $window,
                $project->slug,
                (string) ($flow['public_id'] ?? ''),
                (string) ($flow['flow_token'] ?? ''),
            );
        } catch (Throwable) {
            $this->statusMessage = 'No hemos podido registrar el voto. Tu selección sigue pendiente; inténtalo de nuevo.';

            return;
        }

        match ($result->status) {
            CastVoteStatus::Recorded,
            CastVoteStatus::AlreadyRecorded => $this->showSuccess($result->projectSlug),
            CastVoteStatus::AlreadyVoted => $this->showAlreadyVoted(),
            CastVoteStatus::ProjectUnavailable => $this->returnToSelectionWithMissingProjectMessage(),
            CastVoteStatus::WindowUnavailable => $this->showWindowUnavailable(),
            CastVoteStatus::VerificationExpired => $this->returnToEmailWithMessage('La verificación ha caducado. Solicita un código nuevo.'),
            CastVoteStatus::VerificationRequired => $this->returnToEmailWithMessage('Solicita y verifica el código antes de confirmar.'),
            CastVoteStatus::SessionExpired => $this->returnToEmailWithSessionMessage(),
        };
    }

    public function startAgain(): void
    {
        if ($this->restoreTerminalVote()) {
            return;
        }

        $this->abandonFlow();
        $this->resetValidation();
        $this->email = '';
        $this->code = '';
        $this->maskedEmail = null;
        $this->statusMessage = null;
        if ($this->hasCurrentPublishedProject()) {
            $this->showScreen('email');

            return;
        }

        $this->showScreen('selection');
    }

    public function render(VotingWindowService $windowService): View
    {
        $window = $this->currentWindow();
        $windowStatus = $windowService->status($window);

        return view('livewire.vote-page', [
            'projects' => $this->publishedProjects(),
            'selectedProject' => $this->selectedProject(),
            'windowStatus' => $windowStatus,
            'windowMessage' => $this->windowMessage($windowStatus),
            'projectsUrl' => $this->context()->isBeta() ? '/beta/#proyectos' : '/#proyectos',
        ])->layout('components.layouts.public', [
            'title' => 'Vota por una candidatura | El Talentón 2026',
            'description' => 'Participa en el voto popular de El Talentón 2026 con correo verificado.',
            'footerConnected' => false,
            'beta' => $this->context()->isBeta(),
            'voteAction' => [
                'href' => $this->context()->isBeta() ? '/beta/votar' : '/votar',
                'statusLabel' => $windowStatus === VotingWindowStatus::Open ? 'Votación disponible' : 'Consulta el estado de la votación',
                'linksToProjectVote' => $windowStatus === VotingWindowStatus::Open,
            ],
        ]);
    }

    /** @return Collection<int, Project> */
    private function publishedProjects(): Collection
    {
        return Project::query()->published()->orderedForDisplay()->get();
    }

    private function currentWindow(): ?VotingWindow
    {
        return VotingWindow::query()->where('event_key', $this->context()->eventKey)->first();
    }

    private function context(): VotingContext
    {
        return VotingContext::fromKey($this->votingContext);
    }

    private function selectedProject(): ?Project
    {
        $flow = $this->sessionFlow();

        if (($flow['terminal'] ?? false) === true && $this->hasUsableSessionFlow()) {
            return $this->findProject($this->selectedProjectSlug);
        }

        return $this->findPublishedProject($this->selectedProjectSlug);
    }

    private function findProject(?string $slug): ?Project
    {
        if (blank($slug)) {
            return null;
        }

        return Project::query()->where('slug', $slug)->first();
    }

    private function findPublishedProject(?string $slug): ?Project
    {
        if (blank($slug)) {
            return null;
        }

        return Project::query()->published()->where('slug', $slug)->first();
    }

    private function hasCurrentPublishedProject(): bool
    {
        if ($this->selectedProject() instanceof Project) {
            return true;
        }

        $this->returnToSelectionWithMissingProjectMessage();

        return false;
    }

    private function returnToSelectionWithMissingProjectMessage(bool $announceScreen = true): void
    {
        $this->resetValidation();

        if (! $this->flowIsVerified()) {
            $this->abandonFlow();
            $this->clearEditableFlowState();
        }

        $this->selectedProjectSlug = null;
        $this->proyecto = null;
        $this->selectionMessage = 'No hemos encontrado esa candidatura. Elige una de la lista.';
        $this->showScreen('selection', $announceScreen);
    }

    private function returnToCleanSelection(bool $announceScreen = true): void
    {
        $this->resetValidation();

        if (! $this->flowIsVerified()) {
            $this->abandonFlow();
            $this->clearEditableFlowState();
        }

        $this->selectedProjectSlug = null;
        $this->proyecto = null;
        $this->selectionMessage = null;
        $this->showScreen('selection', $announceScreen);
    }

    private function activateProject(Project $project, bool $syncUrl, bool $announceScreen = true): void
    {
        $this->resetValidation();

        if (
            $this->selectedProjectSlug !== null
            && $this->selectedProjectSlug !== $project->slug
            && ! $this->flowIsVerified()
        ) {
            $this->abandonFlow();
            $this->clearEditableFlowState();
        }

        $this->selectedProjectSlug = $project->slug;

        if ($syncUrl) {
            $this->proyecto = $project->slug;
        }

        $this->selectionMessage = null;
        $this->showScreen($this->flowIsVerified() ? 'review' : 'email', $announceScreen);
    }

    private function reconcileProjectFromUrl(bool $announceScreen = true): void
    {
        if ($this->reconcilingProyecto) {
            return;
        }

        $this->reconcilingProyecto = true;

        try {
            if ($this->proyecto === null || trim($this->proyecto) === '') {
                $this->returnToCleanSelection($announceScreen);

                return;
            }

            $project = $this->findPublishedProject($this->proyecto);

            if (! $project instanceof Project) {
                $this->returnToSelectionWithMissingProjectMessage($announceScreen);

                return;
            }

            $this->activateProject($project, syncUrl: false, announceScreen: $announceScreen);
        } finally {
            $this->reconcilingProyecto = false;
        }
    }

    /** @return array<string, mixed> */
    private function sessionFlow(): array
    {
        $flow = session()->get($this->context()->flowSessionKey(), []);

        if (! is_array($flow)) {
            return [];
        }

        if ($flow !== [] && ($flow['flow_version'] ?? null) !== self::FLOW_VERSION) {
            session()->forget($this->context()->flowSessionKey());

            return [];
        }

        return $flow;
    }

    private function hasUsableSessionFlow(): bool
    {
        $flow = $this->sessionFlow();

        return is_int($flow['window_id'] ?? null)
            && ($flow['flow_version'] ?? null) === self::FLOW_VERSION
            && is_string($flow['public_id'] ?? null)
            && is_string($flow['flow_token'] ?? null);
    }

    private function hasDecoyFlow(): bool
    {
        $flow = $this->sessionFlow();

        return ($flow['decoy'] ?? false) === true
            && is_int($flow['window_id'] ?? null)
            && ($flow['flow_version'] ?? null) === self::FLOW_VERSION
            && is_string($flow['decoy_id'] ?? null)
            && $flow['decoy_id'] !== '';
    }

    private function decoyResendRetryAfter(int $requestedAt): int
    {
        $availableAt = CarbonImmutable::createFromTimestampUTC($requestedAt)->addSeconds(
            (int) config('voting.verification.resend_cooldown_seconds', 60),
        );

        return (int) ceil(CarbonImmutable::now('UTC')->diffInSeconds($availableAt, false));
    }

    private function flowIsVerified(): bool
    {
        $flow = $this->sessionFlow();

        return ($flow['verified'] ?? false) === true && $this->hasUsableSessionFlow();
    }

    private function restoreTerminalVote(): bool
    {
        $flow = $this->sessionFlow();

        if (($flow['terminal_already_voted'] ?? false) === true) {
            $window = $this->currentWindow();

            if (! $window instanceof VotingWindow || ($flow['window_id'] ?? null) !== $window->id) {
                session()->forget($this->context()->flowSessionKey());

                return false;
            }

            $this->showAlreadyVoted();

            return true;
        }

        if (($flow['terminal'] ?? false) !== true || ! $this->hasUsableSessionFlow()) {
            return false;
        }

        $window = $this->currentWindow();

        if (! $window instanceof VotingWindow || ($flow['window_id'] ?? null) !== $window->id) {
            session()->forget($this->context()->flowSessionKey());

            return false;
        }

        $verification = VoteVerification::query()
            ->where('voting_window_id', $window->id)
            ->where('public_id', $flow['public_id'])
            ->first(['id', 'flow_token_hash', 'used_at']);

        if (
            ! $verification instanceof VoteVerification
            || $verification->flow_token_hash === null
            || ! hash_equals($verification->flow_token_hash, hash('sha256', (string) $flow['flow_token']))
            || $verification->used_at === null
            || $verification->used_at->isBefore(
                CarbonImmutable::now('UTC')->subDays(
                    max(0, (int) config('voting.retention.consumed_tombstone_days', 7)),
                ),
            )
        ) {
            session()->forget($this->context()->flowSessionKey());

            return false;
        }

        $vote = Vote::query()
            ->where('voting_window_id', $window->id)
            ->where('verification_id', $verification->id)
            ->first(['project_id']);
        $project = $vote instanceof Vote
            ? Project::query()->find($vote->project_id)
            : null;

        if (! $project instanceof Project) {
            session()->forget($this->context()->flowSessionKey());

            return false;
        }

        $this->showSuccess($project->slug);

        return true;
    }

    /** @param array<string, mixed> $flow */
    private function sessionVerification(?VotingWindow $window, array $flow): ?VoteVerification
    {
        if (! $window instanceof VotingWindow || ! is_string($flow['public_id'] ?? null)) {
            return null;
        }

        return VoteVerification::query()
            ->where('voting_window_id', $window->id)
            ->where('public_id', $flow['public_id'])
            ->first();
    }

    private function abandonFlow(): void
    {
        if (config('app.vota_results_read_only')) {
            session()->forget($this->context()->flowSessionKey());

            return;
        }

        $flow = $this->sessionFlow();

        if (($flow['decoy'] ?? false) === true && is_string($flow['decoy_id'] ?? null)) {
            app(NeutralVerificationControls::class)->forget($flow['decoy_id']);
        }

        if (is_int($flow['window_id'] ?? null) && is_string($flow['public_id'] ?? null)) {
            DB::transaction(function () use ($flow): void {
                $verification = VoteVerification::query()
                    ->where('voting_window_id', $flow['window_id'])
                    ->where('public_id', $flow['public_id'])
                    ->lockForUpdate()
                    ->first();

                if (! $verification instanceof VoteVerification || $verification->used_at !== null) {
                    return;
                }

                $verification->forceFill([
                    'active_slot' => null,
                    'email_encrypted' => null,
                    'flow_token_hash' => null,
                    'code_hash' => null,
                    'ip_hash' => null,
                    'delivery_claim_token' => null,
                    'delivery_claimed_at' => null,
                ])->save();
            });
        }

        session()->forget($this->context()->flowSessionKey());
    }

    private function clearEditableFlowState(): void
    {
        $this->email = '';
        $this->code = '';
        $this->maskedEmail = null;
        $this->resendRetryAfterSeconds = null;
        $this->statusMessage = null;
    }

    /** @param array<string, mixed> $flow */
    private function showVerifiedReview(array $flow): void
    {
        $flow['verified'] = true;
        session()->put($this->context()->flowSessionKey(), $flow);
        $this->statusMessage = 'Código verificado. Revisa la candidatura antes de confirmar.';
        $this->showScreen('review');
    }

    private function showAlreadyVoted(): void
    {
        $flow = $this->sessionFlow();

        if (is_int($flow['window_id'] ?? null)) {
            session()->put($this->context()->flowSessionKey(), [
                'flow_version' => self::FLOW_VERSION,
                'window_id' => $flow['window_id'],
                'terminal_already_voted' => true,
            ]);
        } else {
            session()->forget($this->context()->flowSessionKey());
        }

        $this->resetValidation();
        $this->clearEditableFlowState();
        $this->selectedProjectSlug = null;
        $this->proyecto = null;
        $this->selectionMessage = null;
        $this->showScreen('already-voted');
    }

    private function showSuccess(?string $actualProjectSlug): void
    {
        if ($actualProjectSlug !== null) {
            $project = $this->findProject($actualProjectSlug);

            if ($project instanceof Project) {
                $this->selectedProjectSlug = $project->slug;
                $this->proyecto = $project->slug;
            }
        }

        $flow = $this->sessionFlow();
        $flow['verified'] = true;
        $flow['terminal'] = true;
        session()->put($this->context()->flowSessionKey(), $flow);
        $this->email = '';
        $this->code = '';
        $this->maskedEmail = null;
        $this->statusMessage = null;
        $this->showScreen('success');
    }

    private function returnToEmailWithSessionMessage(): void
    {
        $this->returnToEmailWithMessage('La sesión ha caducado. Solicita un código nuevo para continuar.');
    }

    private function returnToEmailWithMessage(string $message): void
    {
        session()->forget($this->context()->flowSessionKey());
        $this->code = '';
        $this->maskedEmail = null;
        $this->statusMessage = $message;
        $this->showScreen($this->selectedProject() instanceof Project ? 'email' : 'selection');
    }

    private function showWindowUnavailable(): void
    {
        $status = app(VotingWindowService::class)->status($this->currentWindow());
        $this->statusMessage = $this->windowMessage($status);
        $this->showScreen('window-unavailable');
    }

    private function handleRequestStatus(RequestVerificationStatus $status, ?int $retryAfter): void
    {
        $this->resendRetryAfterSeconds = $retryAfter;

        if ($status === RequestVerificationStatus::RateLimited) {
            $this->rememberResendRateLimit($retryAfter);
        } elseif ($status === RequestVerificationStatus::Cooldown) {
            $this->clearResendRateLimit();
        }

        if ($status === RequestVerificationStatus::InvalidEmail) {
            $this->showFieldError('email', 'vote-email', 'Introduce un correo con un formato válido.');

            return;
        }

        if ($status === RequestVerificationStatus::SessionExpired) {
            $this->returnToEmailWithMessage('La sesión ha caducado. Introduce de nuevo tu correo.');

            return;
        }

        if ($status === RequestVerificationStatus::WindowUnavailable) {
            $this->showWindowUnavailable();

            return;
        }

        if ($status === RequestVerificationStatus::Accepted) {
            $this->statusMessage = 'Revisa tu correo para continuar.';

            return;
        }

        if ($status === RequestVerificationStatus::Cooldown) {
            $this->statusMessage = 'Espera '.max(1, $retryAfter ?? 1).' segundos antes de solicitar otro código.';
        } elseif ($status === RequestVerificationStatus::RateLimited) {
            $this->statusMessage = self::RESEND_RATE_LIMITED_MESSAGE;
        } else {
            $this->statusMessage = 'No hemos podido validar el formulario. Recarga la página e inténtalo de nuevo.';
        }

        $this->focusField('vote-request-status');
    }

    private function rememberResendRateLimit(?int $retryAfter): void
    {
        $flow = $this->sessionFlow();

        if ($flow === [] || $retryAfter === null) {
            return;
        }

        $flow['resend_rate_limited'] = true;
        $flow['resend_rate_limited_until'] = CarbonImmutable::now('UTC')
            ->addSeconds(max(1, $retryAfter))
            ->getTimestamp();
        session()->put($this->context()->flowSessionKey(), $flow);
    }

    private function clearResendRateLimit(): void
    {
        $flow = $this->sessionFlow();

        if ($flow === [] || ! array_key_exists('resend_rate_limited', $flow)) {
            return;
        }

        unset($flow['resend_rate_limited'], $flow['resend_rate_limited_until']);
        session()->put($this->context()->flowSessionKey(), $flow);
    }

    /** @param array<string, mixed> $flow
     * @return array{active: bool, retry_after: int|null}
     */
    private function resendRateLimitState(array $flow): array
    {
        if (($flow['resend_rate_limited'] ?? false) !== true) {
            return ['active' => false, 'retry_after' => null];
        }

        $limitedUntil = $flow['resend_rate_limited_until'] ?? null;

        if (! is_int($limitedUntil)) {
            $this->clearResendRateLimit();

            return ['active' => false, 'retry_after' => null];
        }

        $remaining = $limitedUntil - CarbonImmutable::now('UTC')->getTimestamp();

        if ($remaining > 0) {
            return ['active' => true, 'retry_after' => $remaining];
        }

        $this->clearResendRateLimit();

        return ['active' => false, 'retry_after' => null];
    }

    private function showCodeError(string $message): void
    {
        $this->showFieldError('code', 'vote-code', $message);
    }

    private function showFieldError(string $field, string $target, string $message): void
    {
        $this->statusMessage = null;
        $this->addError($field, $message);
        $this->focusField($target);
    }

    private function focusField(string $target): void
    {
        $this->dispatch('vote-field-error', target: $target);
    }

    private function windowMessage(VotingWindowStatus $status): string
    {
        return match ($status) {
            VotingWindowStatus::Upcoming => 'La votación abrirá próximamente. Puedes consultar las candidaturas mientras tanto.',
            VotingWindowStatus::Closed => 'La votación está cerrada. Las candidaturas siguen disponibles.',
            VotingWindowStatus::TemporaryError => 'La votación no está disponible temporalmente. Vuelve a intentarlo más tarde.',
            VotingWindowStatus::Open => 'La votación está abierta.',
        };
    }

    private function showScreen(string $screen, bool $announce = true): void
    {
        $changed = $this->screen !== $screen;
        $this->screen = $screen;

        if ($announce && $changed) {
            $this->dispatch('vote-screen-changed');
        }
    }

    private function maskEmail(string $email): string
    {
        $separator = strrpos($email, '@');

        if ($separator === false) {
            return '***';
        }

        $local = substr($email, 0, $separator);
        $domain = substr($email, $separator + 1);
        $firstCharacter = function_exists('grapheme_substr')
            ? grapheme_substr($local, 0, 1)
            : mb_substr($local, 0, 1, 'UTF-8');

        if (! is_string($firstCharacter)) {
            $firstCharacter = mb_substr($local, 0, 1, 'UTF-8');
        }

        return $firstCharacter.'***@'.$domain;
    }
}
