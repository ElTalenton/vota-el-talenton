<?php

namespace App\Voting\Verification;

use Illuminate\Contracts\Cache\Repository;
use LogicException;

final readonly class LocalVerificationCodeSender implements VerificationCodeSender
{
    public function __construct(private Repository $cache) {}

    public function send(VerificationDelivery $delivery): void
    {
        $this->ensureAllowed();
        $this->cache->put($this->key($delivery->publicId), [
            'code' => $delivery->code,
            'generation' => $delivery->generation,
        ], max(1, $delivery->ttlSeconds));
    }

    public function probeDispatch(): void
    {
        $this->ensureAllowed();
    }

    public function peek(string $publicId): ?string
    {
        $this->ensureAllowed();
        $value = $this->cache->get($this->key($publicId));

        return is_array($value) && is_string($value['code'] ?? null)
            ? $value['code']
            : null;
    }

    public function consume(string $publicId): ?string
    {
        $this->ensureAllowed();
        $value = $this->cache->pull($this->key($publicId));

        return is_array($value) && is_string($value['code'] ?? null)
            ? $value['code']
            : null;
    }

    private function ensureAllowed(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Local verification delivery is unavailable in this environment.');
        }
    }

    private function key(string $publicId): string
    {
        return 'voting:local-code:'.hash('sha256', $publicId);
    }
}
