<?php

use App\Enums\SecurityEventType;
use App\Livewire\VotePage;
use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Casting\CastVote;
use App\Voting\Identity\NetworkSignalHasher;
use App\Voting\Identity\VoterIdentityHasher;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\NeutralVerificationControls;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\SecurityEventRecorder;
use App\Voting\Verification\VerificationCodeSender;
use App\Voting\Verification\VerificationDelivery;
use App\Voting\Verification\VerificationDeliveryException;
use App\Voting\Verification\VerifyVotingCode;
use App\Voting\Verification\VerifyVotingStatus;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
        'voting.identity_key' => 'task-four-page-test-key',
        'voting.rate_limits.request_email.max_attempts' => 50,
        'voting.rate_limits.verify_email.max_attempts' => 50,
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('completes email code review explicit confirmation and success without exposing secrets', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $email = 'Voter@example.com';

    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->assertSet('screen', 'email')
        ->set('email', $email)
        ->call('submitEmail')
        ->assertHasNoErrors()
        ->assertSet('screen', 'code')
        ->assertSet('email', '')
        ->assertSet('maskedEmail', 'v***@example.com')
        ->assertSee('Código enviado')
        ->assertDontSee($email);

    $verification = VoteVerification::query()->sole();
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    $component
        ->set('code', $code)
        ->call('submitCode')
        ->assertSet('screen', 'review')
        ->assertSee('Revisa tu voto')
        ->assertSee($project->project_name)
        ->assertDontSee($email);

    expect(Vote::query()->count())->toBe(0);

    $component
        ->call('confirmVote')
        ->assertSet('screen', 'success')
        ->assertSee('Tu voto se ha registrado')
        ->assertSee('Ver las candidaturas')
        ->assertDontSee('recuento', false)
        ->assertDontSee($email);

    expect(Vote::query()->count())->toBe(1);
});

it('does not allow confirmation before a code has unlocked review', function () {
    votePageOpenWindow();
    $project = votePageProject();

    Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->call('confirmVote')
        ->assertSet('screen', 'email')
        ->assertSee('Solicita y verifica el código antes de confirmar.');

    expect(Vote::query()->count())->toBe(0);
});

it('keeps opaque verification identifiers and flow secret out of the Livewire snapshot', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'private-flow@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();

    $html = $component->html();

    expect($html)->not->toContain($verification->public_id)
        ->and($html)->not->toContain('verificationPublicId')
        ->and($html)->not->toContain('flowToken')
        ->and($html)->not->toContain($verification->flow_token_hash);
});

it('allows changing candidature after verification while preserving the server-side verified flow', function () {
    votePageOpenWindow();
    $first = votePageProject(['slug' => 'first-project']);
    $second = votePageProject(['slug' => 'second-project', 'display_order' => 2]);
    $component = Livewire::withQueryParams(['proyecto' => $first->slug])
        ->test(VotePage::class)
        ->set('email', 'change@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    $component
        ->set('code', $code)
        ->call('submitCode')
        ->assertSet('screen', 'review')
        ->call('changeProject')
        ->assertSet('screen', 'selection')
        ->set('selectedProjectSlug', $second->slug)
        ->call('continueWithProject')
        ->assertSet('screen', 'review')
        ->assertSee($second->project_name)
        ->call('confirmVote')
        ->assertSet('screen', 'success');

    expect(Vote::query()->sole()->project_id)->toBe($second->id);
});

it('abandons the prior verification when editing email and starts a clean challenge', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'first@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $component
        ->call('editEmail')
        ->assertSet('screen', 'email')
        ->assertSet('maskedEmail', null);

    expect($verification->fresh()->active_slot)->toBeNull()
        ->and($verification->fresh()->email_encrypted)->toBeNull()
        ->and($verification->fresh()->flow_token_hash)->toBeNull()
        ->and($verification->fresh()->code_hash)->toBeNull();
});

it('maps wrong expired attempts resend cooldown and available resend into accessible public states', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'states@example.test')
        ->call('submitEmail')
        ->set('code', '999999')
        ->call('submitCode')
        ->assertSet('screen', 'code')
        ->assertSee('El código no coincide')
        ->call('resendCode')
        ->assertSee('Espera')
        ->assertSee('antes de solicitar otro código');

    $verification = VoteVerification::query()->sole();
    $verification->update(['last_sent_at' => now()->subMinutes(2)]);

    $component
        ->call('resendCode')
        ->assertSee('Solicitud recibida')
        ->assertSet('code', '');

    $verification->refresh()->update(['expires_at' => now()]);
    $component
        ->set('code', '123456')
        ->call('submitCode')
        ->assertSee('El código ha caducado');
});

it('uses neutral guidance after an accepted resend delivers and rotates the code', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $sender = new VotePageDeliverySpy(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $sender);
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-resend-copy@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $before = $verification->fresh();
    $oldCode = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $component
        ->call('refreshResendAvailability')
        ->call('resendCode')
        ->assertSet('statusMessage', 'Solicitud recibida. Revisa tu correo y, si te llega un código nuevo, utiliza el más reciente.')
        ->assertDontSee('Te hemos enviado un código nuevo')
        ->assertDontSee('El anterior ya no es válido');

    $after = $verification->fresh();
    $newCode = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    expect($sender->count())->toBe(2)
        ->and($sender->probeCount())->toBe(0)
        ->and($after->code_generation)->toBe($before->code_generation + 1)
        ->and($after->resend_count)->toBe($before->resend_count + 1)
        ->and($after->code_hash)->not->toBe($before->code_hash)
        ->and($newCode)->not->toBe($oldCode)
        ->and(Hash::check((string) $oldCode, (string) $after->code_hash))->toBeFalse()
        ->and(Hash::check((string) $newCode, (string) $after->code_hash))->toBeTrue();
});

it('uses the same neutral guidance when accepted resend delivery is suppressed and keeps the prior code usable', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 3, 'decay_minutes' => 15],
    ]);
    votePageOpenWindow();
    $project = votePageProject();
    $sender = new VotePageDeliverySpy(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $sender);
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'suppressed-resend-copy@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $before = $verification->fresh();
    $oldCode = app(LocalVerificationCodeSender::class)->peek($verification->public_id);
    requestVotePageCode('suppressed-resend-copy@example.test');
    requestVotePageCode('suppressed-resend-copy@example.test');

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $component
        ->call('refreshResendAvailability')
        ->call('resendCode')
        ->assertSet('statusMessage', 'Solicitud recibida. Revisa tu correo y, si te llega un código nuevo, utiliza el más reciente.')
        ->assertDontSee('Te hemos enviado un código nuevo')
        ->assertDontSee('El anterior ya no es válido');

    $after = $verification->fresh();

    expect($sender->count())->toBe(1)
        ->and($sender->probeCount())->toBe(3)
        ->and($after->code_generation)->toBe($before->code_generation)
        ->and($after->resend_count)->toBe($before->resend_count)
        ->and($after->code_hash)->toBe($before->code_hash)
        ->and(app(LocalVerificationCodeSender::class)->peek($verification->public_id))->toBe($oldCode);

    $component
        ->set('code', $oldCode)
        ->call('submitCode')
        ->assertSet('screen', 'review');
});

it('shows when sending another code becomes available after cooldown', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'available@example.test')
        ->call('submitEmail')
        ->call('resendCode')
        ->assertSee('antes de solicitar otro código');

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');

    $component
        ->call('refreshResendAvailability')
        ->assertSee('Ya puedes solicitar otro código.');
});

it('keeps real and neutral resend rate limits terminal until their quota window expires', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 3, 'decay_minutes' => 15],
    ]);
    $window = votePageOpenWindow();
    $project = votePageProject();
    $rateLimitedMessage = 'Has realizado demasiadas solicitudes. Espera unos minutos antes de continuar.';
    $availableMessage = 'Ya puedes solicitar otro código.';

    $captureRateLimitSequence = function ($component) use ($rateLimitedMessage): array {
        foreach (['18:01:00', '18:02:00'] as $time) {
            CarbonImmutable::setTestNow('2026-08-13 '.$time.' UTC');
            $component
                ->call('refreshResendAvailability')
                ->call('resendCode')
                ->assertSet('statusMessage', 'Solicitud recibida. Revisa tu correo y, si te llega un código nuevo, utiliza el más reciente.');
        }

        CarbonImmutable::setTestNow('2026-08-13 18:03:00 UTC');
        $component
            ->call('refreshResendAvailability')
            ->call('resendCode')
            ->assertSet('statusMessage', $rateLimitedMessage)
            ->assertSet('resendRetryAfterSeconds', 720)
            ->assertDispatched('vote-field-error', target: 'vote-request-status')
            ->assertSee($rateLimitedMessage);
        $states = [votePagePublicCodeState($component)];

        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);

        CarbonImmutable::setTestNow('2026-08-13 18:04:00 UTC');
        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);

        CarbonImmutable::setTestNow('2026-08-13 18:15:00 UTC');
        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);

        return $states;
    };

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-poll-limit@example.test')
        ->call('submitEmail');
    $realStates = $captureRateLimitSequence($real);

    $window->update(['closes_at' => now()]);
    $real
        ->call('resendCode')
        ->assertSet('screen', 'window-unavailable');
    $realWindowMessage = $real->get('statusMessage');
    $real->call('refreshResendAvailability')->assertSet('statusMessage', $realWindowMessage);

    $window->update(['closes_at' => null]);
    Cache::flush();
    session()->forget('voting.public-flow');
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    requestVotePageCode('neutral-poll-limit@example.test');
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-poll-limit@example.test')
        ->call('submitEmail');
    $neutralStates = $captureRateLimitSequence($neutral);

    session()->forget('voting.public-flow');
    $neutral->call('refreshResendAvailability');
    $neutralSessionMessage = $neutral->get('statusMessage');
    $neutral
        ->call('refreshResendAvailability')
        ->assertSet('screen', 'email')
        ->assertSet('statusMessage', $neutralSessionMessage);

    expect($realStates)->toBe([
        ['screen' => 'code', 'status' => $rateLimitedMessage, 'retry' => 720],
        ['screen' => 'code', 'status' => $rateLimitedMessage, 'retry' => 720],
        ['screen' => 'code', 'status' => $rateLimitedMessage, 'retry' => 660],
        ['screen' => 'code', 'status' => $availableMessage, 'retry' => 0],
    ])->and($neutralStates)->toBe($realStates)
        ->and($realWindowMessage)->toBe('La votación está cerrada. Las candidaturas siguen disponibles.')
        ->and($neutralSessionMessage)->toBe('La sesión ha caducado. Solicita un código nuevo para continuar.');
});

it('does not persist transient limiter contention as an exhausted resend quota', function () {
    config([
        'session.lifetime' => 2880,
        'voting.rate_limits.request_email' => ['max_attempts' => 50, 'decay_minutes' => 15],
    ]);
    $window = votePageOpenWindow();
    $project = votePageProject();
    $signalHasher = app(NetworkSignalHasher::class);
    $rateLimitedMessage = 'Has realizado demasiadas solicitudes. Espera unos minutos antes de continuar.';
    $availableMessage = 'Ya puedes solicitar otro código.';

    $captureContentionSequence = function ($component, string $requestSignal) use ($signalHasher, $rateLimitedMessage): array {
        $emailKey = 'voting:request:email:'.$signalHasher->forEmailPurpose('request', $requestSignal);
        $lock = Cache::lock('voting:rate-lock:'.hash('sha256', $emailKey), 5);
        expect($lock->get())->toBeTrue();

        try {
            $component
                ->call('resendCode')
                ->assertSet('statusMessage', $rateLimitedMessage)
                ->assertSet('resendRetryAfterSeconds', null)
                ->assertDispatched('vote-field-error', target: 'vote-request-status');
        } finally {
            $lock->release();
        }

        $states = [votePagePublicCodeState($component)];
        $component
            ->call('refreshResendAvailability')
            ->assertSet('resendRetryAfterSeconds', 60);
        $states[] = votePagePublicCodeState($component);

        CarbonImmutable::setTestNow('2026-08-13 18:00:59 UTC');
        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);

        CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);

        CarbonImmutable::setTestNow('2026-08-14 18:00:00 UTC');
        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);

        return $states;
    };

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-contention@example.test')
        ->call('submitEmail');
    $realFlow = session()->get('voting.public-flow');
    $realSignal = $signalHasher->forFlowPurpose('request', $realFlow['flow_token']);
    $realStates = $captureContentionSequence($real, $realSignal);

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $window->update(['closes_at' => now()]);
    $real->call('resendCode')->assertSet('screen', 'window-unavailable');
    $realWindowMessage = $real->get('statusMessage');
    $real->call('refreshResendAvailability')->assertSet('statusMessage', $realWindowMessage);

    $window->update(['closes_at' => null]);
    Cache::flush();
    session()->forget('voting.public-flow');
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    requestVotePageCode('neutral-contention@example.test');
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-contention@example.test')
        ->call('submitEmail');
    $neutralFlow = session()->get('voting.public-flow');
    $neutralState = app(NeutralVerificationControls::class)->load($neutralFlow['decoy_id']);
    $neutralStates = $captureContentionSequence($neutral, $neutralState->surrogateSignal);

    session()->forget('voting.public-flow');
    $neutral->call('refreshResendAvailability');
    $neutralSessionMessage = $neutral->get('statusMessage');
    $neutral
        ->call('refreshResendAvailability')
        ->assertSet('screen', 'email')
        ->assertSet('statusMessage', $neutralSessionMessage);

    expect($realStates)->toBe([
        ['screen' => 'code', 'status' => $rateLimitedMessage, 'retry' => null],
        ['screen' => 'code', 'status' => $rateLimitedMessage, 'retry' => 60],
        ['screen' => 'code', 'status' => $rateLimitedMessage, 'retry' => 1],
        ['screen' => 'code', 'status' => $availableMessage, 'retry' => 0],
        ['screen' => 'code', 'status' => $availableMessage, 'retry' => 0],
    ])->and($neutralStates)->toBe($realStates)
        ->and($realWindowMessage)->toBe('La votación está cerrada. Las candidaturas siguen disponibles.')
        ->and($neutralSessionMessage)->toBe('La sesión ha caducado. Solicita un código nuevo para continuar.');
});

it('cleans malformed legacy resend limit markers without weakening finite deadlines', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $rateLimitedMessage = 'Has realizado demasiadas solicitudes. Espera unos minutos antes de continuar.';
    $availableMessage = 'Ya puedes solicitar otro código.';
    $initialMessage = 'Código enviado. Revisa tu correo e introduce las seis cifras.';

    $captureLegacySequence = function ($component, mixed $malformedUntil): array {
        $flow = session()->get('voting.public-flow');
        $flow['resend_rate_limited'] = true;
        $flow['resend_rate_limited_until'] = $malformedUntil;
        session()->put('voting.public-flow', $flow);

        $component
            ->call('refreshResendAvailability')
            ->assertSet('resendRetryAfterSeconds', 60);
        $states = [votePagePublicCodeState($component)];
        $clearedFlow = session()->get('voting.public-flow');

        CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);

        $finiteFlow = session()->get('voting.public-flow');
        $finiteFlow['resend_rate_limited'] = true;
        $finiteFlow['resend_rate_limited_until'] = CarbonImmutable::now('UTC')->addSeconds(300)->getTimestamp();
        session()->put('voting.public-flow', $finiteFlow);
        $component->call('refreshResendAvailability');
        $states[] = votePagePublicCodeState($component);
        $preservedFlow = session()->get('voting.public-flow');

        expect($clearedFlow)->not->toHaveKeys(['resend_rate_limited', 'resend_rate_limited_until'])
            ->and($preservedFlow['resend_rate_limited'] ?? null)->toBeTrue()
            ->and($preservedFlow['resend_rate_limited_until'] ?? null)->toBeInt();

        return $states;
    };

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-legacy-marker@example.test')
        ->call('submitEmail');
    $realStates = $captureLegacySequence($real, null);

    Cache::flush();
    session()->forget('voting.public-flow');
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    requestVotePageCode('neutral-legacy-marker@example.test');
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-legacy-marker@example.test')
        ->call('submitEmail');
    $neutralStates = $captureLegacySequence($neutral, 'malformed-deadline');

    expect($realStates)->toBe([
        ['screen' => 'code', 'status' => $initialMessage, 'retry' => 60],
        ['screen' => 'code', 'status' => $availableMessage, 'retry' => 0],
        ['screen' => 'code', 'status' => $rateLimitedMessage, 'retry' => 300],
    ])->and($neutralStates)->toBe($realStates);
});

it('shows too many attempts after the configured maximum', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'attempts@example.test')
        ->call('submitEmail');

    foreach (range(1, 5) as $attempt) {
        $component->set('code', '999999')->call('submitCode');
    }

    $component->assertSet('screen', 'code')
        ->assertSee('Has alcanzado el límite de intentos');
});

it('shows already voted only after a valid mailbox code has been verified', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'already@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    Vote::query()->create([
        'voting_window_id' => $verification->voting_window_id,
        'project_id' => $project->id,
        'voter_identity_hash' => $verification->email_hash,
        'verification_id' => $verification->id,
    ]);
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    $component
        ->set('code', $code)
        ->call('submitCode')
        ->assertSet('screen', 'already-voted')
        ->assertSee('Este correo ya ha votado')
        ->assertDontSee('resultado', false);
});

it('renders upcoming closed and temporary window failures without starting a flow', function (string $state, ?string $opensAt, ?string $closesAt, string $copy) {
    if ($state !== 'temporary') {
        VotingWindow::query()->create([
            'event_key' => (string) config('voting.window.event_key'),
            'opens_at' => $opensAt,
            'closes_at' => $closesAt,
            'timezone' => 'Atlantic/Canary',
        ]);
    }
    votePageProject();

    $response = $this->get('/votar')->assertOk();

    $response->assertSee($copy)
        ->assertDontSee('Enviar código');
})->with([
    'upcoming' => ['upcoming', null, null, 'La votación abrirá próximamente'],
    'closed' => ['closed', '2026-08-13 17:00:00 UTC', '2026-08-13 18:00:00 UTC', 'La votación está cerrada'],
    'temporary error' => ['temporary', null, null, 'La votación no está disponible temporalmente'],
]);

it('keeps locked server state immutable from a Livewire payload', function () {
    votePageOpenWindow();
    $project = votePageProject();

    expect(fn () => Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('votingContext', 'talenton-2026-beta'))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('never makes the local verification code available in staging or production', function (string $environment) {
    votePageOpenWindow();
    $project = votePageProject();
    $this->app->detectEnvironment(fn (): string => $environment);

    $this->get('/votar?proyecto='.$project->slug)
        ->assertOk()
        ->assertDontSee('Código local')
        ->assertDontSee('123456');
})->with(['staging', 'production']);

it('renders the same code-sent state for a neutral accepted request without public flow identifiers', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $flow = requestVotePageCode('neutral@example.test');
    $verification = VoteVerification::query()->where('public_id', $flow->publicId)->sole();
    $verification->update(['verified_at' => now()]);

    Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->assertSee('Código enviado')
        ->assertDontSee('ya ha votado', false)
        ->assertDontSee('sesión', false)
        ->set('code', '123456')
        ->call('submitCode')
        ->assertSet('screen', 'code')
        ->assertSee('El código no coincide')
        ->assertDontSee('sesión', false)
        ->call('resendCode')
        ->assertSet('screen', 'code')
        ->assertSee('Espera')
        ->assertDontSee('sesión', false);

    expect(VoteVerification::query()->count())->toBe(1);
});

it('places a second session for a pending email into an indistinguishable decoy without rotating delivery', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $deliverySpy = new VotePageDeliverySpy(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $deliverySpy);

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'parity-fresh@example.test')
        ->call('submitEmail');
    $realState = votePagePublicCodeState($real);
    $realMaskedEmail = $real->get('maskedEmail');
    session()->forget('voting.public-flow');

    $owner = requestVotePageCode('pending-protected@example.test');
    $pending = VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $before = $pending->fresh();
    $deliveriesBeforeSecondSession = $deliverySpy->count();
    session()->forget('voting.public-flow');
    $generatedValues = [];
    $generatedHash = 'private-neutral-state-hash';
    $probeHashCounts = [];
    Hash::partialMock()
        ->shouldReceive('make')
        ->once()
        ->andReturnUsing(function (string $value) use (&$generatedValues, $generatedHash): string {
            $generatedValues[] = $value;

            return $generatedHash;
        });
    $boundarySender = Mockery::mock(VerificationCodeSender::class);
    $boundarySender->shouldNotReceive('send');
    $boundarySender
        ->shouldReceive('probeDispatch')
        ->once()
        ->andReturnUsing(function () use (&$generatedValues, &$probeHashCounts): void {
            $probeHashCounts[] = count($generatedValues);
        });
    app()->instance(VerificationCodeSender::class, $boundarySender);

    $secondSession = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'pending-protected@example.test')
        ->call('submitEmail');
    $decoyFlow = session()->get('voting.public-flow');
    $decoyState = app(NeutralVerificationControls::class)->load($decoyFlow['decoy_id']);
    $after = $pending->fresh();
    $serializedSession = json_encode(session()->all());
    $serializedEvents = SecurityEvent::query()->get()->map->getAttributes()->toJson();

    expect(votePagePublicCodeState($secondSession))->toBe($realState)
        ->and($secondSession->get('maskedEmail'))->toBe($realMaskedEmail)
        ->and($decoyFlow)->toMatchArray(['decoy' => true, 'window_id' => $before->voting_window_id])
        ->and($decoyFlow)->not->toHaveKeys(['public_id', 'flow_token', 'email', 'email_hash', 'identifier'])
        ->and($deliverySpy->count())->toBe($deliveriesBeforeSecondSession)
        ->and($after->public_id)->toBe($before->public_id)
        ->and($after->flow_token_hash)->toBe($before->flow_token_hash)
        ->and($after->code_hash)->toBe($before->code_hash)
        ->and($after->code_generation)->toBe($before->code_generation)
        ->and($after->last_sent_at->equalTo($before->last_sent_at))->toBeTrue()
        ->and($generatedValues)->toHaveCount(1)
        ->and($generatedValues[0])->toMatch('/^[0-9]{6}$/')
        ->and($probeHashCounts)->toBe([1])
        ->and($decoyState?->codeHash)->toBe($generatedHash)
        ->and($serializedSession)->not->toContain($generatedValues[0])
        ->and($serializedSession)->not->toContain($generatedHash)
        ->and($secondSession->html())->not->toContain($generatedValues[0])
        ->and($secondSession->html())->not->toContain($generatedHash)
        ->and($serializedEvents)->not->toContain($generatedValues[0])
        ->and($serializedEvents)->not->toContain($generatedHash);
});

it('shows the same honest delivery error for fresh and active-flow requests when dispatch is unavailable', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $owner = requestVotePageCode('active-delivery-error@example.test');
    $verification = VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $before = $verification->getAttributes();
    session()->forget('voting.public-flow');
    $sender = new VotePageThrowingDeliverySender;
    app()->instance(VerificationCodeSender::class, $sender);

    $fresh = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'fresh-delivery-error@example.test')
        ->call('submitEmail');
    $freshState = [
        'screen' => $fresh->get('screen'),
        'status' => $fresh->get('statusMessage'),
        'has_flow' => session()->has('voting.public-flow'),
    ];
    session()->forget('voting.public-flow');

    $active = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'active-delivery-error@example.test')
        ->call('submitEmail');
    $activeState = [
        'screen' => $active->get('screen'),
        'status' => $active->get('statusMessage'),
        'has_flow' => session()->has('voting.public-flow'),
    ];

    expect($freshState)->toBe([
        'screen' => 'email',
        'status' => 'No hemos podido enviar el código. Vuelve a intentarlo en unos minutos.',
        'has_flow' => false,
    ])->and($activeState)->toBe($freshState)
        ->and($sender->sendCount)->toBe(1)
        ->and($sender->probeCount)->toBe(1)
        ->and($verification->fresh()->getAttributes())->toBe($before);
});

it('keeps fresh and active-email resend quotas identical after an initial outage recovers', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 3, 'decay_minutes' => 15],
    ]);
    votePageOpenWindow();
    $project = votePageProject();

    $freshFailure = new VotePageThrowingDeliverySender;
    app()->instance(VerificationCodeSender::class, $freshFailure);
    $fresh = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'fresh-outage-recovery@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'email');
    app()->forgetInstance(VerificationCodeSender::class);
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
    $fresh->call('submitEmail');
    $freshStates = [votePagePublicCodeState($fresh)];
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $fresh->call('refreshResendAvailability')->call('resendCode');
    $freshStates[] = votePagePublicCodeState($fresh);
    $fresh->call('resendCode');
    $freshStates[] = votePagePublicCodeState($fresh);

    Cache::flush();
    session()->forget('voting.public-flow');
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $targetEmail = 'active-outage-recovery@example.test';
    requestVotePageCode($targetEmail);
    session()->forget('voting.public-flow');
    $activeFailure = new VotePageThrowingDeliverySender;
    app()->instance(VerificationCodeSender::class, $activeFailure);
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', $targetEmail)
        ->call('submitEmail')
        ->assertSet('screen', 'email');
    app()->forgetInstance(VerificationCodeSender::class);
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
    $neutral->call('submitEmail');
    $neutralFlow = session()->get('voting.public-flow');
    $cachedState = Cache::get('voting:neutral-flow:'.hash('sha256', $neutralFlow['decoy_id']));
    $neutralStates = [votePagePublicCodeState($neutral)];
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $neutral->call('refreshResendAvailability')->call('resendCode');
    $neutralStates[] = votePagePublicCodeState($neutral);
    $neutral->call('resendCode');
    $neutralStates[] = votePagePublicCodeState($neutral);
    $targetIdentity = app(VoterIdentityHasher::class)->hash($targetEmail);
    $decoySignals = SecurityEvent::query()
        ->where('verification_public_id', $neutralFlow['decoy_id'])
        ->pluck('email_hash')
        ->all();

    expect($freshStates)->toBe([
        [
            'screen' => 'code',
            'status' => 'Código enviado. Revisa tu correo e introduce las seis cifras.',
            'retry' => null,
        ],
        [
            'screen' => 'code',
            'status' => 'Solicitud recibida. Revisa tu correo y, si te llega un código nuevo, utiliza el más reciente.',
            'retry' => null,
        ],
        [
            'screen' => 'code',
            'status' => 'Espera 60 segundos antes de solicitar otro código.',
            'retry' => 60,
        ],
    ])->and($neutralStates)->toBe($freshStates)
        ->and($freshFailure->sendCount)->toBe(1)
        ->and($activeFailure->probeCount)->toBe(1)
        ->and(json_encode($cachedState))->not->toContain($targetIdentity)
        ->and(json_encode($decoySignals))->not->toContain($targetIdentity);
});

it('keeps real and neutral accepted resend failures indistinguishable after advancing both states', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-resend-outage@example.test')
        ->call('submitEmail');
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $realFailure = new VotePageThrowingDeliverySender;
    app()->instance(VerificationCodeSender::class, $realFailure);
    $real->call('refreshResendAvailability')->call('resendCode');
    $realState = votePagePublicCodeState($real);
    $real->call('resendCode');
    $realCooldownState = votePagePublicCodeState($real);

    Cache::flush();
    session()->forget('voting.public-flow');
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    app()->forgetInstance(VerificationCodeSender::class);
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
    requestVotePageCode('neutral-resend-outage@example.test');
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-resend-outage@example.test')
        ->call('submitEmail');
    $neutralFlow = session()->get('voting.public-flow');
    $neutralControls = app(NeutralVerificationControls::class);
    $before = $neutralControls->load($neutralFlow['decoy_id']);
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $neutralFailure = new VotePageLockCheckingThrowingDeliverySender($neutralFlow['decoy_id']);
    app()->instance(VerificationCodeSender::class, $neutralFailure);
    $neutral->call('refreshResendAvailability')->call('resendCode');
    $neutralState = votePagePublicCodeState($neutral);
    $after = $neutralControls->load($neutralFlow['decoy_id']);
    $neutral->call('resendCode');

    expect($realState)->toBe([
        'screen' => 'code',
        'status' => 'No hemos podido enviar otro código. Vuelve a intentarlo en unos minutos.',
        'retry' => 0,
    ])->and($neutralState)->toBe($realState)
        ->and(votePagePublicCodeState($neutral))->toBe($realCooldownState)
        ->and($realFailure->sendCount)->toBe(1)
        ->and($realFailure->probeCount)->toBe(0)
        ->and($neutralFailure->sendCount)->toBe(0)
        ->and($neutralFailure->probeCount)->toBe(1)
        ->and($neutralFailure->probeLockAvailable)->toBeTrue()
        ->and($before)->not->toBeNull()
        ->and($after)->not->toBeNull()
        ->and($after?->generation)->toBe($before?->generation + 1)
        ->and($after?->requestedAt)->toBe(CarbonImmutable::now('UTC')->getTimestamp())
        ->and($after?->codeHash)->not->toBe($before?->codeHash);
});

it('keeps real and neutral code states indistinguishable through cooldown boundary and resend without neutral delivery', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $deliverySpy = new VotePageDeliverySpy(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $deliverySpy);

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-parity@example.test')
        ->call('submitEmail');
    $realVerification = VoteVerification::query()->sole();
    $realStates = [votePagePublicCodeState($real)];
    $real->call('refreshResendAvailability');
    $realStates[] = votePagePublicCodeState($real);

    CarbonImmutable::setTestNow('2026-08-13 18:00:59 UTC');
    $real->call('refreshResendAvailability');
    $realStates[] = votePagePublicCodeState($real);

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $real->call('refreshResendAvailability');
    $realStates[] = votePagePublicCodeState($real);

    $deliveriesBefore = $deliverySpy->count();
    $real->call('resendCode');
    $afterReal = $deliverySpy->count();
    $realStates[] = votePagePublicCodeState($real);

    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $existing = requestVotePageCode('neutral-parity@example.test');
    $neutralVerification = VoteVerification::query()->where('public_id', $existing->publicId)->sole();
    $neutralVerification->update(['verified_at' => now()]);
    $neutralDeliveryBaseline = $deliverySpy->count();
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-parity@example.test')
        ->call('submitEmail');
    $neutralFlow = session()->get('voting.public-flow');
    $neutralStates = [votePagePublicCodeState($neutral)];
    $neutral->call('refreshResendAvailability');
    $neutralStates[] = votePagePublicCodeState($neutral);

    CarbonImmutable::setTestNow('2026-08-13 18:00:59 UTC');
    $neutral->call('refreshResendAvailability');
    $neutralStates[] = votePagePublicCodeState($neutral);

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $neutral->call('refreshResendAvailability');
    $neutralStates[] = votePagePublicCodeState($neutral);
    $neutral->call('resendCode');
    $neutralStates[] = votePagePublicCodeState($neutral);
    $neutralFlowAfterResend = session()->get('voting.public-flow');

    expect($neutralStates)->toBe($realStates)
        ->and($afterReal)->toBe($deliveriesBefore + 1)
        ->and($deliverySpy->count())->toBe($neutralDeliveryBaseline)
        ->and(VoteVerification::query()->count())->toBe(2)
        ->and($realVerification->fresh()->resend_count)->toBe(1)
        ->and($neutralVerification->fresh()->resend_count)->toBe(0)
        ->and($neutralFlow)->not->toHaveKeys(['public_id', 'flow_token', 'email', 'email_hash', 'identifier'])
        ->and($neutralFlowAfterResend)->not->toHaveKeys(['public_id', 'flow_token', 'email', 'email_hash', 'identifier']);
});

it('gives a neutral flow a fresh request budget without caching or auditing the target identity', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 2, 'decay_minutes' => 15],
    ]);
    votePageOpenWindow();
    $project = votePageProject();

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'fresh-request-budget@example.test')
        ->call('submitEmail');
    $realStates = [votePagePublicCodeState($real)];
    $real->call('resendCode');
    $realStates[] = votePagePublicCodeState($real);
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $real->call('refreshResendAvailability')->call('resendCode');
    $realStates[] = votePagePublicCodeState($real);

    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $targetEmail = 'target-history@example.test';
    requestVotePageCode($targetEmail);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', $targetEmail)
        ->call('submitEmail');
    $neutralFlow = session()->get('voting.public-flow');
    $cacheKey = 'voting:neutral-flow:'.hash('sha256', $neutralFlow['decoy_id']);
    $cachedState = Cache::get($cacheKey);
    $targetIdentity = app(VoterIdentityHasher::class)->hash($targetEmail);
    $surrogateSignal = $cachedState['surrogate_signal'] ?? null;
    $neutralStates = [votePagePublicCodeState($neutral)];
    $neutral->call('resendCode');
    $neutralStates[] = votePagePublicCodeState($neutral);
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $neutral->call('refreshResendAvailability')->call('resendCode');
    $neutralStates[] = votePagePublicCodeState($neutral);
    $decoyEvents = SecurityEvent::query()
        ->where('verification_public_id', $neutralFlow['decoy_id'])
        ->get();
    $decoyEventSignals = $decoyEvents->pluck('email_hash')->all();

    expect($neutralStates)->toBe($realStates)
        ->and($cachedState)->toBeArray()
        ->and($cachedState['generation'] ?? null)->toBe(1)
        ->and($surrogateSignal)->toBeString()->toHaveLength(64)
        ->and(json_encode($cachedState))->not->toContain($targetEmail)
        ->and(json_encode($cachedState))->not->toContain($targetIdentity)
        ->and($decoyEvents)->not->toBeEmpty()
        ->and($decoyEventSignals)->each->toBe($surrogateSignal)
        ->and(json_encode($decoyEventSignals))->not->toContain($targetEmail)
        ->and(json_encode($decoyEventSignals))->not->toContain($targetIdentity)
        ->and(json_encode($neutralFlow))->not->toContain($surrogateSignal)
        ->and($neutral->html())->not->toContain($surrogateSignal)
        ->and($decoyEvents->first()->toJson())->not->toContain($surrogateSignal);
});

it('gives a neutral flow the same fresh verification budget despite target attempt history', function () {
    config([
        'voting.rate_limits.verify_email' => ['max_attempts' => 2, 'decay_minutes' => 15],
    ]);
    $window = votePageOpenWindow();
    $project = votePageProject();

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'fresh-verify-budget@example.test')
        ->call('submitEmail');
    $realFlow = session()->get('voting.public-flow');
    VoteVerification::query()
        ->where('public_id', $realFlow['public_id'])
        ->sole()
        ->forceFill(['code_hash' => Hash::make('654321')])
        ->save();
    $realStates = [];

    foreach (range(1, 3) as $attempt) {
        $real->set('code', '123456')->call('submitCode');
        $realStates[] = votePagePublicVerificationState($real);
    }

    $targetEmail = 'target-verify-history@example.test';
    $target = requestVotePageCode($targetEmail);
    VoteVerification::query()
        ->where('public_id', $target->publicId)
        ->sole()
        ->forceFill(['code_hash' => Hash::make('654321')])
        ->save();
    expect(app(VerifyVotingCode::class)->execute(
        $window,
        (string) $target->publicId,
        (string) $target->flowToken,
        '123456',
    )->status)->toBe(VerifyVotingStatus::InvalidCode);
    session()->forget('voting.public-flow');

    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', $targetEmail)
        ->call('submitEmail');
    $neutralFlow = session()->get('voting.public-flow');
    $neutralStates = [];

    foreach (range(1, 3) as $attempt) {
        $neutral->set('code', '123456')->call('submitCode');
        $neutralStates[] = votePagePublicVerificationState($neutral);
    }

    $targetIdentity = app(VoterIdentityHasher::class)->hash($targetEmail);
    $decoyEventSignals = SecurityEvent::query()
        ->where('verification_public_id', $neutralFlow['decoy_id'])
        ->pluck('email_hash')
        ->all();

    expect($neutralStates)->toBe($realStates)
        ->and($decoyEventSignals)->not->toBeEmpty()
        ->and(json_encode($decoyEventSignals))->not->toContain($targetEmail)
        ->and(json_encode($decoyEventSignals))->not->toContain($targetIdentity);
});

it('keeps neutral invalid attempts in the same exhausted state as a real code', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-attempts@example.test')
        ->call('submitEmail');
    $realVerification = VoteVerification::query()->sole();
    $realVerification->forceFill(['code_hash' => Hash::make('654321')])->save();
    $realAttemptStates = [];

    foreach (range(1, 5) as $attempt) {
        $real->set('code', '123456')->call('submitCode');
        $realAttemptStates[] = votePagePublicCodeState($real);
    }

    $existing = requestVotePageCode('neutral-attempts@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-attempts@example.test')
        ->call('submitEmail');
    $neutralAttemptStates = [];

    foreach (range(1, 5) as $attempt) {
        $neutral->set('code', '123456')->call('submitCode');
        $neutralAttemptStates[] = votePagePublicCodeState($neutral);
    }

    expect($neutralAttemptStates)->toBe($realAttemptStates);
});

it('keeps exhausted neutral codes terminal while still applying the verification limiter', function () {
    config([
        'voting.rate_limits.verify_email' => ['max_attempts' => 10, 'decay_minutes' => 15],
    ]);
    votePageOpenWindow();
    $project = votePageProject();
    $existing = requestVotePageCode('neutral-exhausted-order@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-exhausted-order@example.test')
        ->call('submitEmail');

    foreach (range(1, 10) as $attempt) {
        $neutral->set('code', '123456')->call('submitCode');
    }

    $neutral->assertSee('Has alcanzado el límite de intentos');
    $neutral->set('code', '123456')->call('submitCode');
    $neutral->assertSee('Has realizado demasiados intentos');
});

it('keeps an expired neutral code in the same generic expired state as a real code', function () {
    votePageOpenWindow();
    $project = votePageProject();

    CarbonImmutable::setTestNow('2026-08-13 18:10:00 UTC');
    $realExpired = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-expiry@example.test')
        ->call('submitEmail');
    $realExpiredVerification = VoteVerification::query()->latest('id')->firstOrFail();
    $realExpiredVerification->forceFill(['code_hash' => Hash::make('654321')])->save();
    CarbonImmutable::setTestNow('2026-08-13 18:20:01 UTC');
    $realExpired->set('code', '123456')->call('submitCode');
    $realExpiredState = votePagePublicCodeState($realExpired);

    CarbonImmutable::setTestNow('2026-08-13 18:10:00 UTC');
    $expiredExisting = requestVotePageCode('neutral-expiry@example.test');
    VoteVerification::query()->where('public_id', $expiredExisting->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutralExpired = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-expiry@example.test')
        ->call('submitEmail');
    CarbonImmutable::setTestNow('2026-08-13 18:20:01 UTC');
    $neutralExpired->set('code', '123456')->call('submitCode');

    $neutralExpired
        ->assertHasErrors(['code' => 'El código ha caducado. Solicita uno nuevo para continuar.'])
        ->assertSet('statusMessage', null);

    expect($neutralExpired->get('screen'))->toBe('code')
        ->and($neutralExpired->html())->not->toContain('sesión')
        ->and(votePagePublicCodeState($neutralExpired))->toBe($realExpiredState);
});

it('does not reveal initial email request activity when only that email limit is exhausted', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
    ]);
    votePageOpenWindow();
    $project = votePageProject();

    Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'activity-oracle@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code');

    session()->forget('voting.public-flow');
    $exhausted = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'activity-oracle@example.test')
        ->call('submitEmail');

    session()->forget('voting.public-flow');
    $untouched = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'untouched-control@example.test')
        ->call('submitEmail');

    expect(votePagePublicCodeState($exhausted))->toBe(votePagePublicCodeState($untouched))
        ->and($exhausted->get('screen'))->toBe('code')
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::RateLimited)->count())->toBe(1);
});

it('applies the real verification limits to neutral code submissions through call eleven', function () {
    config([
        'voting.rate_limits.verify_email' => ['max_attempts' => 10, 'decay_minutes' => 15],
    ]);
    votePageOpenWindow();
    $project = votePageProject();

    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-limit@example.test')
        ->call('submitEmail');
    VoteVerification::query()->sole()->forceFill(['code_hash' => Hash::make('654321')])->save();
    $realStates = [];

    foreach (range(1, 11) as $attempt) {
        $real->set('code', '123456')->call('submitCode');
        $realStates[] = votePagePublicCodeState($real);
    }

    $existing = requestVotePageCode('neutral-limit@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-limit@example.test')
        ->call('submitEmail');
    $neutralStates = [];

    foreach (range(1, 11) as $attempt) {
        $neutral->set('code', '123456')->call('submitCode');
        $neutralStates[] = votePagePublicCodeState($neutral);
    }

    expect($neutralStates)->toBe($realStates);
});

it('applies a closed voting window outcome to a neutral code submission', function () {
    $window = votePageOpenWindow();
    $project = votePageProject();
    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-close@example.test')
        ->call('submitEmail');
    VoteVerification::query()->sole()->forceFill(['code_hash' => Hash::make('654321')])->save();
    $window->update(['closes_at' => now()]);
    $real->set('code', '123456')->call('submitCode');
    $realState = votePagePublicCodeState($real);

    $window->update(['closes_at' => now()->addHour()]);
    $existing = requestVotePageCode('neutral-close@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-close@example.test')
        ->call('submitEmail');
    $window->update(['closes_at' => now()]);
    $neutral->set('code', '123456')->call('submitCode');

    expect(votePagePublicCodeState($neutral))->toBe($realState);
});

it('expires a legacy neutral session through the generic session policy', function () {
    $window = votePageOpenWindow();
    $project = votePageProject();
    session()->put('voting.public-flow', [
        'window_id' => $window->id,
        'decoy' => true,
        'decoy_requested_at' => now()->timestamp,
    ]);

    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('screen', 'code')
        ->call('refreshResendAvailability');

    expect($component->get('screen'))->toBe('email')
        ->and($component->get('statusMessage'))->toBe('La sesión ha caducado. Solicita un código nuevo para continuar.')
        ->and(session()->has('voting.public-flow'))->toBeFalse();
});

it('requires the explicit resend or edit path for direct email reentry on real and neutral flows', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $real = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-reentry@example.test')
        ->call('submitEmail');
    $realFlow = session()->get('voting.public-flow');
    $real->set('email', 'changed@example.test')->call('submitEmail');
    $realState = votePagePublicCodeState($real);
    $realFlowAfterReentry = session()->get('voting.public-flow');

    $existing = requestVotePageCode('neutral-reentry@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-reentry@example.test')
        ->call('submitEmail');
    $neutralFlow = session()->get('voting.public-flow');
    $neutral->set('email', 'changed@example.test')->call('submitEmail');

    expect(votePagePublicCodeState($neutral))->toBe($realState)
        ->and(session()->get('voting.public-flow'))->toBe($neutralFlow)
        ->and($realFlow)->toHaveKeys(['public_id', 'flow_token'])
        ->and($realFlowAfterReentry)->toBe($realFlow);
});

it('renders a neutral non-empty delivery destination after real and decoy session reentry', function () {
    votePageOpenWindow();
    $project = votePageProject();

    Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'real-session-reentry@example.test')
        ->call('submitEmail');
    $realFlow = session()->get('voting.public-flow');

    $realReentry = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->assertSet('screen', 'email')
        ->set('email', 'ignored-real-reentry@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->assertSet('maskedEmail', null)
        ->assertSee('Lo hemos enviado al correo que indicaste.')
        ->assertDontSee('Lo hemos enviado a .');

    $realFlowAfterReentry = session()->get('voting.public-flow');
    session()->forget('voting.public-flow');

    $existing = requestVotePageCode('decoy-session-reentry@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');

    Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'decoy-session-reentry@example.test')
        ->call('submitEmail');
    $decoyFlow = session()->get('voting.public-flow');

    $decoyReentry = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->assertSet('screen', 'email')
        ->set('email', 'ignored-decoy-reentry@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->assertSet('maskedEmail', null)
        ->assertSee('Lo hemos enviado al correo que indicaste.')
        ->assertDontSee('Lo hemos enviado a .');

    expect(votePagePublicCodeState($decoyReentry))->toBe(votePagePublicCodeState($realReentry))
        ->and(session()->get('voting.public-flow'))->toBe($decoyFlow)
        ->and($realFlowAfterReentry)->toBe($realFlow)
        ->and($realFlow)->not->toHaveKeys(['email', 'email_hash', 'masked_email'])
        ->and($decoyFlow)->not->toHaveKeys(['email', 'email_hash', 'masked_email', 'identifier']);
});

it('rotates neutral dummy hash and records accepted resend telemetry without delivery', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $deliverySpy = new VotePageDeliverySpy(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $deliverySpy);
    $existing = requestVotePageCode('neutral-resend-work@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-resend-work@example.test')
        ->call('submitEmail');
    $before = session()->get('voting.public-flow');
    $beforeState = app(NeutralVerificationControls::class)->load($before['decoy_id']);
    $deliveriesBefore = $deliverySpy->count();
    $telemetryBefore = SecurityEvent::query()->where('event_type', 'verification_requested')->count();
    CarbonImmutable::setTestNow(now()->addMinute());
    $neutral->call('refreshResendAvailability')->call('resendCode');
    $after = session()->get('voting.public-flow');
    $afterState = app(NeutralVerificationControls::class)->load($after['decoy_id']);
    $cacheKey = 'voting:neutral-flow:'.hash('sha256', $after['decoy_id']);
    $cachedState = Cache::get($cacheKey);

    expect($beforeState)->not->toBeNull()
        ->and($afterState)->not->toBeNull()
        ->and($afterState->codeHash)->not->toBe($beforeState->codeHash)
        ->and($deliverySpy->count())->toBe($deliveriesBefore)
        ->and(SecurityEvent::query()->where('event_type', 'verification_requested')->count())->toBe($telemetryBefore + 1)
        ->and(SecurityEvent::query()->latest('id')->value('verification_public_id'))->toBe($after['decoy_id'])
        ->and($after)->toHaveKeys(['flow_version', 'window_id', 'decoy', 'decoy_id'])
        ->and($after)->not->toHaveKeys(['email_signal', 'surrogate_signal', 'code_hash', 'attempt_count', 'generation'])
        ->and($cacheKey)->not->toContain('neutral-resend-work@example.test')
        ->and(json_encode($cachedState))->not->toContain('neutral-resend-work@example.test')
        ->and(SecurityEvent::query()->get()->pluck('email_hash')->filter()->every(
            fn (string $value): bool => $value !== 'neutral-resend-work@example.test',
        ))->toBeTrue();
});

it('returns cooldown while the neutral resend flow lock is held without advancing state', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $existing = requestVotePageCode('neutral-lock-resend@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-lock-resend@example.test')
        ->call('submitEmail');
    $before = session()->get('voting.public-flow');
    CarbonImmutable::setTestNow(now()->addMinute());
    $lock = Cache::lock('voting:delivery:'.hash('sha256', $before['decoy_id']), 20);
    expect($lock->get())->toBeTrue();

    try {
        $neutral->call('resendCode');
    } finally {
        $lock->release();
    }

    expect($neutral->get('screen'))->toBe('code')
        ->and($neutral->get('statusMessage'))->toContain('Espera')
        ->and(session()->get('voting.public-flow'))->toBe($before);
});

it('returns a temporary verification state while the neutral submit flow lock is held', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $existing = requestVotePageCode('neutral-lock-submit@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-lock-submit@example.test')
        ->call('submitEmail');
    $before = session()->get('voting.public-flow');
    $lock = Cache::lock('voting:delivery:'.hash('sha256', $before['decoy_id']), 20);
    expect($lock->get())->toBeTrue();

    try {
        $neutral->set('code', '123456')->call('submitCode');
    } finally {
        $lock->release();
    }

    expect($neutral->get('screen'))->toBe('window-unavailable')
        ->and(session()->get('voting.public-flow'))->toBe($before);
});

it('expires a neutral capability when its authoritative cache state is missing', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $existing = requestVotePageCode('neutral-missing-cache@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-missing-cache@example.test')
        ->call('submitEmail');
    $flow = session()->get('voting.public-flow');
    app(NeutralVerificationControls::class)->forget($flow['decoy_id']);

    $neutral->set('code', '123456')->call('submitCode');

    expect($neutral->get('screen'))->toBe('email')
        ->and($neutral->get('statusMessage'))->toContain('sesión')
        ->and(session()->has('voting.public-flow'))->toBeFalse();
});

it('expires a tampered neutral capability without creating or mutating authoritative state', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $existing = requestVotePageCode('neutral-tampered@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-tampered@example.test')
        ->call('submitEmail');
    $original = session()->get('voting.public-flow');
    $tampered = [...$original, 'decoy_id' => (string) Str::uuid()];
    session()->put('voting.public-flow', $tampered);

    $neutral->set('code', '123456')->call('submitCode');

    expect($neutral->get('screen'))->toBe('email')
        ->and(session()->has('voting.public-flow'))->toBeFalse()
        ->and(app(NeutralVerificationControls::class)->load($original['decoy_id']))->not->toBeNull()
        ->and(app(NeutralVerificationControls::class)->load($tampered['decoy_id']))->toBeNull();
});

it('sanitizes neutral resend and verification failures without advancing session state', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $existing = requestVotePageCode('neutral-failure@example.test');
    VoteVerification::query()->where('public_id', $existing->publicId)->sole()->update(['verified_at' => now()]);
    session()->forget('voting.public-flow');
    $neutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'neutral-failure@example.test')
        ->call('submitEmail');
    CarbonImmutable::setTestNow(now()->addMinute());
    $beforeResend = session()->get('voting.public-flow');
    DB::statement(<<<'SQL'
        CREATE TRIGGER vote_page_neutral_audit_failure
        BEFORE INSERT ON security_events
        BEGIN
            SELECT RAISE(ABORT, 'sentinel-neutral-audit-detail');
        END
    SQL);

    try {
        $neutral->call('resendCode')
            ->assertSee('No hemos podido enviar otro código')
            ->assertDontSee('sentinel-neutral-audit-detail');
        expect(session()->get('voting.public-flow'))->toBe($beforeResend);

        $neutral->set('code', '123456')->call('submitCode')
            ->assertSee('No hemos podido verificar el código')
            ->assertDontSee('sentinel-neutral-audit-detail');
        expect(session()->get('voting.public-flow'))->toBe($beforeResend);
    } finally {
        DB::statement('DROP TRIGGER vote_page_neutral_audit_failure');
    }
});

it('expires legacy real and neutral session schemas through one public policy', function () {
    $window = votePageOpenWindow();
    $project = votePageProject();
    $legacyReal = Livewire::withQueryParams(['proyecto' => $project->slug])->test(VotePage::class);
    session()->put('voting.public-flow', [
        'window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'flow_token' => Str::random(64),
        'verified' => false,
    ]);
    $legacyReal->set('screen', 'code')->call('refreshResendAvailability');
    $realState = votePagePublicCodeState($legacyReal);

    session()->put('voting.public-flow', [
        'window_id' => $window->id,
        'decoy' => true,
        'decoy_requested_at' => now()->timestamp,
    ]);
    $legacyNeutral = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('screen', 'code')
        ->call('refreshResendAvailability');

    expect(votePagePublicCodeState($legacyNeutral))->toBe($realState)
        ->and(session()->has('voting.public-flow'))->toBeFalse();
});

it('returns to project selection with a verified flow intact when the chosen project is unpublished', function () {
    votePageOpenWindow();
    $first = votePageProject(['slug' => 'to-unpublish']);
    $second = votePageProject(['slug' => 'still-published', 'display_order' => 2]);
    $component = Livewire::withQueryParams(['proyecto' => $first->slug])
        ->test(VotePage::class)
        ->set('email', 'unpublish@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);
    $component->set('code', $code)->call('submitCode')->assertSet('screen', 'review');
    $first->update(['is_published' => false]);

    $component
        ->call('confirmVote')
        ->assertSet('screen', 'selection')
        ->set('selectedProjectSlug', $second->slug)
        ->call('continueWithProject')
        ->assertSet('screen', 'review')
        ->call('confirmVote')
        ->assertSet('screen', 'success');

    expect(Vote::query()->sole()->project_id)->toBe($second->id);
});

it('keeps a bounded terminal receipt so a repeated Livewire confirmation remains successful', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'double-page@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    $component
        ->set('code', $code)
        ->call('submitCode')
        ->call('confirmVote')
        ->assertSet('screen', 'success')
        ->call('confirmVote')
        ->assertSet('screen', 'success')
        ->assertSee($project->project_name);

    expect(Vote::query()->count())->toBe(1);
});

it('turns an unexpected cast failure into a sanitized retryable message', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'failure@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);
    $component->set('code', $code)->call('submitCode')->assertSet('screen', 'review');
    $cast = Mockery::mock(CastVote::class, [
        app(VotingWindowService::class),
        app(SecurityEventRecorder::class),
    ])->makePartial();
    $cast->allows('execute')->andThrow(new RuntimeException('sentinel-internal-database-detail'));
    app()->instance(CastVote::class, $cast);

    $component
        ->call('confirmVote')
        ->assertSet('screen', 'review')
        ->assertSee('No hemos podido registrar el voto')
        ->assertDontSee('sentinel-internal-database-detail');

    expect(Vote::query()->count())->toBe(0);
});

it('turns an unexpected request failure into a sanitized retryable message', function () {
    votePageOpenWindow();
    $project = votePageProject();
    DB::statement(<<<'SQL'
        CREATE TRIGGER vote_page_synthetic_request_failure
        BEFORE INSERT ON vote_verifications
        BEGIN
            SELECT RAISE(ABORT, 'sentinel-request-database-detail');
        END
    SQL);

    try {
        Livewire::withQueryParams(['proyecto' => $project->slug])
            ->test(VotePage::class)
            ->set('email', 'request-failure@example.test')
            ->call('submitEmail')
            ->assertSet('screen', 'email')
            ->assertSee('No hemos podido enviar el código')
            ->assertDontSee('sentinel-request-database-detail');
    } finally {
        DB::statement('DROP TRIGGER vote_page_synthetic_request_failure');
    }
});

it('turns an unexpected verification failure into a sanitized retryable message', function () {
    votePageOpenWindow();
    $project = votePageProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'verify-failure@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);
    DB::statement(<<<'SQL'
        CREATE TRIGGER vote_page_synthetic_verify_failure
        BEFORE UPDATE ON vote_verifications
        WHEN NEW.verified_at IS NOT NULL
        BEGIN
            SELECT RAISE(ABORT, 'sentinel-verification-database-detail');
        END
    SQL);

    try {
        $component
            ->set('code', $code)
            ->call('submitCode')
            ->assertSet('screen', 'code')
            ->assertSee('No hemos podido verificar el código')
            ->assertDontSee('sentinel-verification-database-detail');
    } finally {
        DB::statement('DROP TRIGGER vote_page_synthetic_verify_failure');
    }
});

function votePageProject(array $attributes = []): Project
{
    return Project::factory()->create([
        'slug' => 'vote-page-real-project',
        'project_name' => '[PROYECTO FICTICIO VOTE PAGE]',
        'team_name' => '[EQUIPO FICTICIO VOTE PAGE]',
        'island' => '[ISLA FICTICIA VOTE PAGE]',
        'display_order' => 1,
        ...$attributes,
    ]);
}

function requestVotePageCode(string $email)
{
    $window = VotingWindow::query()->where('event_key', config('voting.window.event_key'))->sole();

    return app(RequestVerificationCode::class)->execute(
        $window,
        $email,
    );
}

function votePagePublicCodeState($component): array
{
    return [
        'screen' => $component->get('screen'),
        'status' => $component->get('statusMessage'),
        'retry' => $component->get('resendRetryAfterSeconds'),
    ];
}

function votePagePublicVerificationState($component): array
{
    return [
        ...votePagePublicCodeState($component),
        'errors' => $component->errors()->toArray(),
    ];
}

final class VotePageDeliverySpy implements VerificationCodeSender
{
    /** @var list<VerificationDelivery> */
    private array $deliveries = [];

    private int $probes = 0;

    public function __construct(private readonly VerificationCodeSender $delegate) {}

    public function send(VerificationDelivery $delivery): void
    {
        $this->deliveries[] = $delivery;
        $this->delegate->send($delivery);
    }

    public function probeDispatch(): void
    {
        $this->probes++;
        $this->delegate->probeDispatch();
    }

    public function count(): int
    {
        return count($this->deliveries);
    }

    public function probeCount(): int
    {
        return $this->probes;
    }
}

final class VotePageThrowingDeliverySender implements VerificationCodeSender
{
    public int $sendCount = 0;

    public int $probeCount = 0;

    public function send(VerificationDelivery $delivery): void
    {
        $this->sendCount++;

        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }

    public function probeDispatch(): void
    {
        $this->probeCount++;

        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }
}

final class VotePageLockCheckingThrowingDeliverySender implements VerificationCodeSender
{
    public int $sendCount = 0;

    public int $probeCount = 0;

    public ?bool $probeLockAvailable = null;

    public function __construct(private readonly string $decoyId) {}

    public function send(VerificationDelivery $delivery): void
    {
        $this->sendCount++;

        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }

    public function probeDispatch(): void
    {
        $this->probeCount++;
        $lock = Cache::lock('voting:delivery:'.hash('sha256', $this->decoyId), 20);
        $this->probeLockAvailable = $lock->get();

        if ($this->probeLockAvailable) {
            $lock->release();
        }

        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }
}
