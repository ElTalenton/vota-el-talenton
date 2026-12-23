<?php

namespace App\Voting\Identity;

use LogicException;

final class NetworkSignalHasher
{
    public function __construct(
        private readonly ?string $key = null,
    ) {}

    public function forEmail(string $normalizedEmail): string
    {
        return $this->hash('rate-limit-email:v1', $normalizedEmail);
    }

    public function forEmailPurpose(string $purpose, string $emailSignal): string
    {
        return $this->hash('rate-limit-'.$purpose.'-email:v1', $emailSignal);
    }

    public function forFlowPurpose(string $purpose, string $flowToken): string
    {
        return $this->hash('rate-limit-'.$purpose.'-flow:v1', $flowToken);
    }

    private function hash(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose."\0".$value, $this->resolveKey());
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
