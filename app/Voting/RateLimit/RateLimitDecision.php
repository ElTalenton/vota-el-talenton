<?php

namespace App\Voting\RateLimit;

final readonly class RateLimitDecision
{
    public function __construct(
        public bool $allowed,
        public ?string $limitedSignal = null,
        public bool $shouldRecordEvent = false,
        public ?int $retryAfterSeconds = null,
    ) {}
}
