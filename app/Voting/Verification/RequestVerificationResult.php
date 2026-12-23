<?php

namespace App\Voting\Verification;

final readonly class RequestVerificationResult
{
    public function __construct(
        public RequestVerificationStatus $status,
        public ?string $publicId = null,
        public ?string $flowToken = null,
        public ?int $retryAfterSeconds = null,
        private ?string $neutralCodeHash = null,
    ) {}

    public function withNeutralCodeHash(string $neutralCodeHash): self
    {
        return new self(
            $this->status,
            $this->publicId,
            $this->flowToken,
            $this->retryAfterSeconds,
            $neutralCodeHash,
        );
    }

    public function neutralCodeHash(): ?string
    {
        return $this->neutralCodeHash;
    }
}
