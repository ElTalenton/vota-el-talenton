<?php

namespace App\Voting\Verification;

enum RequestVerificationStatus: string
{
    case Accepted = 'accepted';
    case Cooldown = 'cooldown';
    case RateLimited = 'rate_limited';
    case BotRejected = 'bot_rejected';
    case SessionExpired = 'session_expired';
    case WindowUnavailable = 'window_unavailable';
    case InvalidEmail = 'invalid_email';
}
