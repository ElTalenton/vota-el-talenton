<?php

namespace App\Voting\Verification;

final readonly class NeutralVerificationState
{
    public function __construct(
        public string $decoyId,
        public string $surrogateSignal,
        public int $requestedAt,
        public int $attemptCount,
        public int $generation,
        public string $codeHash,
    ) {}

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'decoy_id' => $this->decoyId,
            'surrogate_signal' => $this->surrogateSignal,
            'requested_at' => $this->requestedAt,
            'attempt_count' => $this->attemptCount,
            'generation' => $this->generation,
            'code_hash' => $this->codeHash,
        ];
    }

    /** @param array<string, mixed> $state */
    public static function fromArray(array $state): ?self
    {
        if (
            ! is_string($state['decoy_id'] ?? null)
            || ! is_string($state['surrogate_signal'] ?? null)
            || ! is_int($state['requested_at'] ?? null)
            || ! is_int($state['attempt_count'] ?? null)
            || ! is_int($state['generation'] ?? null)
            || ! is_string($state['code_hash'] ?? null)
        ) {
            return null;
        }

        return new self(
            $state['decoy_id'],
            $state['surrogate_signal'],
            $state['requested_at'],
            $state['attempt_count'],
            $state['generation'],
            $state['code_hash'],
        );
    }
}
