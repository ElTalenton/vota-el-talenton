<?php

namespace App\Enums;

enum VotingWindowStatus: string
{
    case Upcoming = 'upcoming';
    case Open = 'open';
    case Closed = 'closed';
    case TemporaryError = 'temporary_error';
}
