<?php

namespace App\Voting\Results;

final readonly class PublicResultProjection
{
    /**
     * @param  list<PublicPopularResultEntry>  $popularEntries
     */
    public function __construct(
        public ?PublicResultWinner $popularWinner,
        public ?PublicResultWinner $finalWinner,
        public array $popularEntries = [],
        public ?int $popularWinnerScoreHundredths = null,
        public bool $isPreview = false,
    ) {}

    public function hasFinalWinner(): bool
    {
        return $this->finalWinner instanceof PublicResultWinner;
    }

    public function hasPopularWinner(): bool
    {
        return $this->popularWinner instanceof PublicResultWinner;
    }
}
