<?php

namespace App\Voting\Verification;

use Carbon\CarbonInterface;

final class VerificationDeliveryClaim
{
    public function jobTimeoutSeconds(): int
    {
        return max(1, (int) config('voting.delivery.job_timeout_seconds', 15));
    }

    public function effectiveSeconds(): int
    {
        $configured = max(1, (int) config('voting.delivery.claim_ttl_seconds', 60));
        $safetyMargin = max(1, (int) config('voting.delivery.claim_safety_margin_seconds', 1));

        return max($configured, $this->jobTimeoutSeconds() + $safetyMargin);
    }

    public function retryAfterSeconds(CarbonInterface $claimedAt, CarbonInterface $now): ?int
    {
        $expiresAt = $claimedAt->addSeconds($this->effectiveSeconds());

        return $now->lessThan($expiresAt)
            ? max(1, (int) ceil($now->diffInSeconds($expiresAt)))
            : null;
    }
}
