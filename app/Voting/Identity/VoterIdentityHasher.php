<?php

namespace App\Voting\Identity;

use LogicException;

final class VoterIdentityHasher
{
    public function __construct(
        private readonly ?string $key = null,
    ) {}

    public function hash(string $normalizedEmail): string
    {
        return hash_hmac(
            'sha256',
            "voter-identity:v1\0".$normalizedEmail,
            $this->resolveKey(),
        );
    }

    private function resolveKey(): string
    {
        $configuredKey = $this->key ?? config('voting.identity_key');

        if (is_string($configuredKey) && $configuredKey !== '') {
            return $configuredKey;
        }

        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('A dedicated voting identity key is required outside local and testing.');
        }

        $fallbackKey = config('app.key');

        if (! is_string($fallbackKey) || $fallbackKey === '') {
            throw new LogicException('No voting identity key is available.');
        }

        return $fallbackKey;
    }
}
