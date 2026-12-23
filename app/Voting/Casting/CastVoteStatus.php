<?php

namespace App\Voting\Casting;

enum CastVoteStatus: string
{
    case Recorded = 'recorded';
    case AlreadyRecorded = 'already_recorded';
    case AlreadyVoted = 'already_voted';
    case ProjectUnavailable = 'project_unavailable';
    case WindowUnavailable = 'window_unavailable';
    case VerificationRequired = 'verification_required';
    case VerificationExpired = 'verification_expired';
    case SessionExpired = 'session_expired';
}
