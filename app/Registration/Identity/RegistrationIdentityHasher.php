<?php

namespace App\Registration\Identity;

use LogicException;

final class RegistrationIdentityHasher
{
    public function __construct(
        private readonly ?string $key = null,
    ) {}

    public function hash(string $normalizedEmail): string
    {
        return hash_hmac(
            'sha256',
            "registration-identity:v1\0".$normalizedEmail,
            $this->resolveKey(),
        );
    }

    public function forIp(string $ipAddress): string
    {
        return hash_hmac(
            'sha256',
            "registration-rate-limit-ip:v1\0".$ipAddress,
            $this->resolveKey(),
        );
    }

    private function resolveKey(): string
    {
        $configuredKey = $this->key ?? config('registration.identity_key');

        if (is_string($configuredKey) && $configuredKey !== '') {
            return $configuredKey;
        }

        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('A dedicated registration identity key is required outside local and testing.');
        }

        $fallbackKey = config('app.key');

        if (! is_string($fallbackKey) || $fallbackKey === '') {
            throw new LogicException('No registration identity key is available.');
        }

        return $fallbackKey;
    }
}
