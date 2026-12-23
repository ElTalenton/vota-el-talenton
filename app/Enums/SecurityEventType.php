<?php

namespace App\Enums;

enum SecurityEventType: string
{
    case VerificationRequested = 'verification_requested';
    case VerificationSucceeded = 'verification_succeeded';
    case VerificationFailed = 'verification_failed';
    case RateLimited = 'rate_limited';
    case VoteCast = 'vote_cast';
    case DuplicateVote = 'duplicate_vote';
    case VoteExported = 'vote_exported';
    case VotingWindowUpdated = 'voting_window_updated';
    case PopularVoteResultUnpublished = 'popular_vote_result_unpublished';
}
