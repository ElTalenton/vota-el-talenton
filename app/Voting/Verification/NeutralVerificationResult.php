<?php

namespace App\Voting\Verification;

final readonly class NeutralVerificationResult
{
    public function __construct(
        public RequestVerificationStatus|VerifyVotingStatus|null $status,
        public NeutralVerificationState $state,
        public ?int $retryAfterSeconds = null,
    ) {}
}
