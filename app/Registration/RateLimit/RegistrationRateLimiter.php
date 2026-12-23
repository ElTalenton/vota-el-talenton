<?php

namespace App\Registration\RateLimit;

use App\Registration\Identity\RegistrationIdentityHasher;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;

final readonly class RegistrationRateLimiter
{
    public function __construct(
        private RateLimiter $limiter,
        private RegistrationIdentityHasher $hasher,
    ) {}

    public function consume(string $normalizedEmail, string $ipAddress): RegistrationRateLimitDecision
    {
        $emailKey = 'registration:submit:email:'.$this->hasher->hash($normalizedEmail);
        $ipKey = 'registration:submit:ip:'.$this->hasher->forIp($ipAddress);
        $locks = [
            'registration:rate-lock:'.hash('sha256', $emailKey),
            'registration:rate-lock:'.hash('sha256', $ipKey),
        ];
        sort($locks, SORT_STRING);

        $held = [];

        try {
            foreach ($locks as $lockKey) {
                $lock = Cache::lock($lockKey, 5);

                if (! $lock->get()) {
                    return new RegistrationRateLimitDecision(false, 1);
                }

                $held[] = $lock;
            }

            $emailPolicy = $this->policy('submit_email');
            $ipPolicy = $this->policy('submit_ip');

            $emailLimited = $this->limiter->tooManyAttempts($emailKey, $emailPolicy['max_attempts']);
            $ipLimited = $this->limiter->tooManyAttempts($ipKey, $ipPolicy['max_attempts']);

            if ($emailLimited || $ipLimited) {
                $retryAfter = max(
                    $emailLimited ? $this->limiter->availableIn($emailKey) : 0,
                    $ipLimited ? $this->limiter->availableIn($ipKey) : 0,
                );

                return new RegistrationRateLimitDecision(false, max(1, $retryAfter));
            }

            $this->limiter->hit($emailKey, $emailPolicy['decay_minutes'] * 60);
            $this->limiter->hit($ipKey, $ipPolicy['decay_minutes'] * 60);

            return new RegistrationRateLimitDecision(true);
        } finally {
            foreach (array_reverse($held) as $lock) {
                $lock->release();
            }
        }
    }

    /** @return array{max_attempts: int, decay_minutes: int} */
    private function policy(string $name): array
    {
        $configured = config('registration.rate_limits.'.$name);

        return [
            'max_attempts' => (int) ($configured['max_attempts'] ?? 1),
            'decay_minutes' => (int) ($configured['decay_minutes'] ?? 1),
        ];
    }
}
