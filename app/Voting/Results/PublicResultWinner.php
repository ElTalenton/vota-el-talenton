<?php

namespace App\Voting\Results;

final readonly class PublicResultWinner
{
    public function __construct(
        public int $projectId,
        public string $slug,
        public string $projectName,
        public string $teamName,
        public string $island,
        public ?string $imageUrl = null,
    ) {}
}
