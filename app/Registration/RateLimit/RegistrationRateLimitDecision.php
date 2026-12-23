<?php

namespace App\Registration\RateLimit;

final readonly class RegistrationRateLimitDecision
{
    public function __construct(
        public bool $allowed,
        public ?int $retryAfterSeconds = null,
    ) {}
}
