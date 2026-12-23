<?php

namespace App\Voting\Verification;

use App\Enums\SecurityEventType;
use App\Enums\VotingWindowStatus;
use App\Models\VotingWindow;
use App\Voting\RateLimit\VotingRateLimiter;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final readonly class NeutralVerificationControls
{
    private const STATE_PREFIX = 'voting:neutral-flow:';

    public function __construct(
        private VotingWindowService $windowService,
        private VotingRateLimiter $rateLimiter,
        private VerificationCodeSender $sender,
        private SecurityEventRecorder $events,
    ) {}

    public function create(
        VotingWindow $window,
        string $codeHash,
    ): NeutralVerificationState {
        $surrogateSignal = bin2hex(random_bytes(32));
        $this->primeRequestBudget($surrogateSignal, $this->rateLimitScope($window));

        $state = new NeutralVerificationState(
            (string) Str::uuid(),
            $surrogateSignal,
            CarbonImmutable::now('UTC')->getTimestamp(),
            0,
            1,
            $codeHash,
        );

        DB::transaction(function () use ($window, $state): void {
            $lockedWindow = VotingWindow::query()->sharedLock()->find($window->id);

            if (! $lockedWindow instanceof VotingWindow || $this->windowService->status($lockedWindow) !== VotingWindowStatus::Open) {
                throw new \RuntimeException('Voting window unavailable.');
            }

            $this->events->record(
                SecurityEventType::VerificationRequested,
                $state->decoyId,
                $state->surrogateSignal,
                null,
                ['generation' => $state->generation],
                $lockedWindow->id,
            );
        }, 3);

        $this->store($state);

        return $state;
    }

    public function resend(
        VotingWindow $window,
        string $decoyId,
    ): NeutralVerificationResult {
        if ($this->windowService->status($window) !== VotingWindowStatus::Open) {
            return new NeutralVerificationResult(RequestVerificationStatus::WindowUnavailable, $this->missingState($decoyId));
        }

        $state = $this->load($decoyId);

        if (! $state instanceof NeutralVerificationState) {
            return new NeutralVerificationResult(RequestVerificationStatus::SessionExpired, $this->missingState($decoyId));
        }

        $limit = $this->rateLimiter->consume('request', $state->surrogateSignal, $this->rateLimitScope($window));

        if (! $limit->allowed) {
            if ($limit->shouldRecordEvent) {
                $this->recordRateLimit($window, 'request', $state->surrogateSignal, $limit->limitedSignal);
            }

            return new NeutralVerificationResult(
                RequestVerificationStatus::RateLimited,
                $state,
                $limit->retryAfterSeconds,
            );
        }

        $lock = Cache::lock($this->lockKey($state->decoyId), 20);

        if (! $lock->get()) {
            return new NeutralVerificationResult(RequestVerificationStatus::Cooldown, $state);
        }

        try {
            $authoritative = $this->load($state->decoyId);

            if (! $authoritative instanceof NeutralVerificationState) {
                return new NeutralVerificationResult(RequestVerificationStatus::SessionExpired, $state);
            }

            $result = DB::transaction(function () use ($window, $authoritative): NeutralVerificationResult {
                $lockedWindow = VotingWindow::query()->sharedLock()->find($window->id);

                if (! $lockedWindow instanceof VotingWindow || $this->windowService->status($lockedWindow) !== VotingWindowStatus::Open) {
                    return new NeutralVerificationResult(RequestVerificationStatus::WindowUnavailable, $authoritative);
                }

                $now = CarbonImmutable::now('UTC');
                $availableAt = CarbonImmutable::createFromTimestampUTC($authoritative->requestedAt)->addSeconds(
                    (int) config('voting.verification.resend_cooldown_seconds', 60),
                );

                if ($now->lessThan($availableAt)) {
                    return new NeutralVerificationResult(
                        RequestVerificationStatus::Cooldown,
                        $authoritative,
                        (int) ceil($now->diffInSeconds($availableAt)),
                    );
                }

                $next = new NeutralVerificationState(
                    $authoritative->decoyId,
                    $authoritative->surrogateSignal,
                    $now->getTimestamp(),
                    0,
                    $authoritative->generation + 1,
                    Hash::make(bin2hex(random_bytes(32))),
                );

                $this->events->record(
                    SecurityEventType::VerificationRequested,
                    $next->decoyId,
                    $next->surrogateSignal,
                    null,
                    ['generation' => $next->generation],
                    $lockedWindow->id,
                );

                return new NeutralVerificationResult(RequestVerificationStatus::Accepted, $next);
            }, 3);

            if ($result->status === RequestVerificationStatus::Accepted) {
                $this->store($result->state);
            }
        } finally {
            $lock->release();
        }

        if ($result->status === RequestVerificationStatus::Accepted) {
            $this->sender->probeDispatch();
        }

        return $result;
    }

    public function submit(
        VotingWindow $window,
        string $decoyId,
        string $code,
    ): NeutralVerificationResult {
        $state = $this->load($decoyId);

        if (! $state instanceof NeutralVerificationState) {
            return new NeutralVerificationResult(VerifyVotingStatus::SessionExpired, $this->missingState($decoyId));
        }

        $limit = $this->rateLimiter->consume('verify', $state->surrogateSignal, $this->rateLimitScope($window));

        if (! $limit->allowed) {
            if ($limit->shouldRecordEvent) {
                $this->recordRateLimit($window, 'verify', $state->surrogateSignal, $limit->limitedSignal);
            }

            return new NeutralVerificationResult(VerifyVotingStatus::RateLimited, $state);
        }

        $lock = Cache::lock($this->lockKey($state->decoyId), 20);

        if (! $lock->get()) {
            return new NeutralVerificationResult(VerifyVotingStatus::WindowUnavailable, $state);
        }

        try {
            $authoritative = $this->load($state->decoyId);

            if (! $authoritative instanceof NeutralVerificationState) {
                return new NeutralVerificationResult(VerifyVotingStatus::SessionExpired, $state);
            }

            $result = DB::transaction(function () use ($window, $authoritative, $code): NeutralVerificationResult {
                $lockedWindow = VotingWindow::query()->sharedLock()->find($window->id);

                if (! $lockedWindow instanceof VotingWindow || $this->windowService->status($lockedWindow) !== VotingWindowStatus::Open) {
                    return new NeutralVerificationResult(VerifyVotingStatus::WindowUnavailable, $authoritative);
                }

                $now = CarbonImmutable::now('UTC');
                $expiresAt = CarbonImmutable::createFromTimestampUTC($authoritative->requestedAt)->addMinutes(
                    (int) config('voting.verification.ttl_minutes', 10),
                );

                if ($now->greaterThanOrEqualTo($expiresAt)) {
                    return new NeutralVerificationResult(VerifyVotingStatus::Expired, $authoritative);
                }

                $maximum = (int) config('voting.verification.max_attempts', 5);

                if ($authoritative->attemptCount >= $maximum) {
                    return new NeutralVerificationResult(VerifyVotingStatus::AttemptsExhausted, $authoritative);
                }

                Hash::check($code, $authoritative->codeHash);
                $attemptCount = min($maximum, $authoritative->attemptCount + 1);
                $next = new NeutralVerificationState(
                    $authoritative->decoyId,
                    $authoritative->surrogateSignal,
                    $authoritative->requestedAt,
                    $attemptCount,
                    $authoritative->generation,
                    $authoritative->codeHash,
                );
                $this->events->record(
                    SecurityEventType::VerificationFailed,
                    $next->decoyId,
                    $next->surrogateSignal,
                    null,
                    [
                        'generation' => $next->generation,
                        'reason' => $attemptCount >= $maximum ? 'attempts_exhausted' : 'invalid_code',
                    ],
                    $lockedWindow->id,
                );

                return new NeutralVerificationResult(
                    $attemptCount >= $maximum ? VerifyVotingStatus::AttemptsExhausted : VerifyVotingStatus::InvalidCode,
                    $next,
                );
            }, 3);

            if (in_array($result->status, [VerifyVotingStatus::InvalidCode, VerifyVotingStatus::AttemptsExhausted], true)) {
                $this->store($result->state);
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function recordRateLimit(
        VotingWindow $window,
        string $purpose,
        string $surrogateSignal,
        ?string $limitedSignal,
    ): void {
        $this->events->record(
            SecurityEventType::RateLimited,
            emailHash: $surrogateSignal,
            ipHash: null,
            metadata: ['reason' => $purpose, 'signal' => $limitedSignal ?? 'unknown'],
            votingWindowId: $window->id,
        );
    }

    private function lockKey(string $decoyId): string
    {
        return 'voting:delivery:'.hash('sha256', $decoyId);
    }

    private function primeRequestBudget(string $surrogateSignal, ?int $votingWindowId): void
    {
        // Prime the unlinkable email-side surrogate for its first follow-up request.
        $decision = $this->rateLimiter->seedEmailSignal('request', $surrogateSignal, $votingWindowId);

        if (! $decision->allowed) {
            throw new \RuntimeException('Neutral verification controls unavailable.');
        }
    }

    public function load(string $decoyId): ?NeutralVerificationState
    {
        $value = Cache::get($this->stateKey($decoyId));

        return is_array($value) ? NeutralVerificationState::fromArray($value) : null;
    }

    public function forget(string $decoyId): void
    {
        Cache::forget($this->stateKey($decoyId));
    }

    private function store(NeutralVerificationState $state): void
    {
        Cache::put(
            $this->stateKey($state->decoyId),
            $state->toArray(),
            max(1, (int) config('session.lifetime', 120) * 60),
        );
    }

    private function stateKey(string $decoyId): string
    {
        return self::STATE_PREFIX.hash('sha256', $decoyId);
    }

    private function rateLimitScope(VotingWindow $window): ?int
    {
        return $window->event_key === 'talenton-2026-beta' ? $window->id : null;
    }

    private function missingState(string $decoyId): NeutralVerificationState
    {
        return new NeutralVerificationState($decoyId, '', 0, 0, 1, '');
    }
}
