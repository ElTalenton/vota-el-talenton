<?php

namespace App\Voting\Results;

final readonly class PublicPopularResultEntry
{
    public function __construct(
        public int $position,
        public int $projectId,
        public string $slug,
        public string $projectName,
        public string $teamName,
        public string $island,
        public ?string $imageUrl,
        public int $shareTenths,
        public bool $isWinner,
    ) {}
}
