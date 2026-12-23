<?php

namespace App\Registration;

enum SubmitRegistrationStatus: string
{
    case Closed = 'closed';
    case Registered = 'registered';
    case AlreadyRegistered = 'already_registered';
    case RateLimited = 'rate_limited';
    case BotRejected = 'bot_rejected';
    case InvalidEmail = 'invalid_email';
}
