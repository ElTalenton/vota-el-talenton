<?php

namespace App\Voting\Admin;

final readonly class VotingProjectMetric
{
    public function __construct(
        public int $projectId,
        public int $displayOrder,
        public string $projectName,
        public string $teamName,
        public string $island,
        public bool $isPublished,
        public int $validVotes,
        public int $percentageTenths,
    ) {}
}
