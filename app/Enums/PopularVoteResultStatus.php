<?php

namespace App\Enums;

enum PopularVoteResultStatus: string
{
    case Decided = 'decided';
    case Tied = 'tied';
    case Empty = 'empty';
}
