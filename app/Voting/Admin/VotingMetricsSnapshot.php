<?php

namespace App\Voting\Admin;

use App\Enums\VotingWindowStatus;
use Carbon\CarbonImmutable;

final readonly class VotingMetricsSnapshot
{
    /**
     * @param  list<VotingProjectMetric>  $projects
     */
    public function __construct(
        public int $windowId,
        public VotingWindowStatus $windowStatus,
        public ?CarbonImmutable $opensAtUtc,
        public ?CarbonImmutable $closesAtUtc,
        public string $timezone,
        public int $totalValidVotes,
        public array $projects,
        public ?CarbonImmutable $lastVoteAtUtc,
        public ?int $verificationRequests,
        public ?int $verificationFailures,
        public ?int $rateLimitedEvents,
        public null $flaggedEvents,
        public ?CarbonImmutable $operationalPeriodStartsAtUtc,
        public CarbonImmutable $capturedAtUtc,
        public ?CarbonImmutable $publishedAtUtc = null,
    ) {}
}
