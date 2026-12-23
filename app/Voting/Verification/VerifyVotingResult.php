<?php

namespace App\Voting\Verification;

final readonly class VerifyVotingResult
{
    public function __construct(public VerifyVotingStatus $status) {}
}
