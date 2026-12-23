<?php

namespace App\Voting\Context;

final readonly class VotingContext
{
    public const REAL = 'real';

    public const BETA = 'beta';

    private function __construct(
        public string $key,
        public string $eventKey,
    ) {}

    public static function real(): self
    {
        return new self(self::REAL, (string) config('voting.window.event_key'));
    }

    public static function beta(): self
    {
        return new self(self::BETA, 'talenton-2026-beta');
    }

    public static function fromKey(string $key): self
    {
        return $key === self::BETA ? self::beta() : self::real();
    }

    public function isBeta(): bool
    {
        return $this->key === self::BETA;
    }

    public function flowSessionKey(): string
    {
        return $this->isBeta() ? 'voting.public-flow.beta' : 'voting.public-flow';
    }
}
