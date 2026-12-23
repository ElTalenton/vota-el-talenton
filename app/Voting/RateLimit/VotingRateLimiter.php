<?php

namespace App\Voting\RateLimit;

use App\Voting\Identity\NetworkSignalHasher;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final readonly class VotingRateLimiter
{
    public function __construct(
        private RateLimiter $limiter,
        private NetworkSignalHasher $hasher,
    ) {}

    public function consume(string $purpose, string $emailSignal, ?int $votingWindowId = null): RateLimitDecision
    {
        return $this->consumeEmailSignal($purpose, $emailSignal, $votingWindowId);
    }

    public function seedEmailSignal(string $purpose, string $emailSignal, ?int $votingWindowId = null): RateLimitDecision
    {
        return $this->consumeEmailSignal($purpose, $emailSignal, $votingWindowId);
    }

    public function consumeEmailSignal(string $purpose, string $emailSignal, ?int $votingWindowId = null): RateLimitDecision
    {
        $emailKey = $this->key($purpose, $this->hasher->forEmailPurpose($purpose, $emailSignal), $votingWindowId);
        $lock = Cache::lock('voting:rate-lock:'.hash('sha256', $emailKey), 5);

        if (! $lock->get()) {
            return new RateLimitDecision(false, 'busy');
        }

        try {
            $policy = $this->policy($purpose.'_email');
            $attempts = $this->limiter->attempts($emailKey);
            $limited = $this->limiter->tooManyAttempts($emailKey, $policy['max_attempts']);

            $this->limiter->hit($emailKey, $policy['decay_minutes'] * 60);

            return $limited
                ? new RateLimitDecision(
                    false,
                    'email',
                    $attempts === $policy['max_attempts'],
                    max(1, $this->limiter->availableIn($emailKey)),
                )
                : new RateLimitDecision(true);
        } finally {
            $lock->release();
        }
    }

    public function refundEmailSignal(string $purpose, string $emailSignal, ?int $votingWindowId = null): bool
    {
        $emailKey = $this->key($purpose, $this->hasher->forEmailPurpose($purpose, $emailSignal), $votingWindowId);
        $lock = Cache::lock('voting:rate-lock:'.hash('sha256', $emailKey), 5);

        try {
            return (bool) $lock->block(5, function () use ($purpose, $emailKey): bool {
                if ((int) $this->limiter->attempts($emailKey) <= 0) {
                    return true;
                }

                $policy = $this->policy($purpose.'_email');
                $remaining = (int) $this->limiter->decrement(
                    $emailKey,
                    $policy['decay_minutes'] * 60,
                );

                if ($remaining < 0) {
                    $this->limiter->clear($emailKey);
                }

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /** @return array{max_attempts: int, decay_minutes: int} */
    private function policy(string $name): array
    {
        $configured = config('voting.rate_limits.'.$name);

        return [
            'max_attempts' => (int) ($configured['max_attempts'] ?? 1),
            'decay_minutes' => (int) ($configured['decay_minutes'] ?? 1),
        ];
    }

    private function key(string $purpose, string $hashedSignal, ?int $votingWindowId): string
    {
        $prefix = $votingWindowId === null ? 'voting' : 'voting:window:'.$votingWindowId;

        return $prefix.':'.$purpose.':email:'.$hashedSignal;
    }
}
