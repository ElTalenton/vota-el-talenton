<?php

namespace App\Voting\Casting;

final readonly class CastVoteResult
{
    public function __construct(
        public CastVoteStatus $status,
        public ?string $projectSlug = null,
    ) {}
}
