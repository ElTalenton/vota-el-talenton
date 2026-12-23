<?php

namespace App\Registration;

final readonly class SubmitRegistrationResult
{
    public function __construct(
        public SubmitRegistrationStatus $status,
        public ?int $retryAfterSeconds = null,
    ) {}
}
