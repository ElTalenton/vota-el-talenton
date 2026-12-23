<?php

namespace App\Voting\Window;

use App\Enums\VotingWindowStatus;
use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class VotingWindowService
{
    public function status(
        ?VotingWindow $window,
        ?CarbonInterface $at = null,
    ): VotingWindowStatus {
        if ($window === null) {
            return VotingWindowStatus::TemporaryError;
        }

        $at ??= CarbonImmutable::now('UTC');

        if ($window->closes_at !== null && $at->greaterThanOrEqualTo($window->closes_at)) {
            return VotingWindowStatus::Closed;
        }

        if ($window->opens_at === null || $at->lessThan($window->opens_at)) {
            return VotingWindowStatus::Upcoming;
        }

        return VotingWindowStatus::Open;
    }
}
