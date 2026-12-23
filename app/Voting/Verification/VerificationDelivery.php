<?php

namespace App\Voting\Verification;

final readonly class VerificationDelivery
{
    public function __construct(
        public string $publicId,
        public int $generation,
        public string $normalizedEmail,
        public string $code,
        public int $ttlSeconds,
    ) {}
}
