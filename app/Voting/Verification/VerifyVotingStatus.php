<?php

namespace App\Voting\Verification;

enum VerifyVotingStatus: string
{
    case Verified = 'verified';
    case AlreadyVerified = 'already_verified';
    case InvalidCode = 'invalid_code';
    case Expired = 'expired';
    case AttemptsExhausted = 'attempts_exhausted';
    case RateLimited = 'rate_limited';
    case SessionExpired = 'session_expired';
    case WindowUnavailable = 'window_unavailable';
    case AlreadyVoted = 'already_voted';
}
