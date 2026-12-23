<?php

namespace App\Voting\Verification;

use App\Mail\VotingVerificationCode;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

final class SendVoteVerificationEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout;

    public function __construct(
        public readonly string $verificationPublicId,
        public readonly int $deliveryVersion,
        public readonly string $normalizedEmail,
        public readonly string $code,
    ) {
        $this->timeout = app(VerificationDeliveryClaim::class)->jobTimeoutSeconds();
        $this->onQueue((string) config('voting.delivery.queue', 'verification-mail'));
        $this->afterCommit();
    }

    public function handle(VerificationMailerPolicy $policy): void
    {
        if (! app()->bound(Encrypter::class)) {
            throw new VerificationDeliveryException('Verification delivery is unavailable.');
        }

        $mailer = $policy->assertSafe();
        $claimTtl = app(VerificationDeliveryClaim::class)->effectiveSeconds();
        $lock = Cache::lock(
            'voting:delivery:'.hash('sha256', $this->verificationPublicId),
            $claimTtl,
        );

        if (! $lock->get()) {
            throw new VerificationDeliveryException('Verification email delivery is temporarily unavailable.');
        }

        $claimToken = Str::random(64);
        $claimHash = hash('sha256', $claimToken);

        try {
            $claimed = $this->acquireClaim($claimHash, $claimTtl);

            if ($claimed === null) {
                return;
            }

            if ($claimed === false) {
                throw new VerificationDeliveryException('Verification email delivery is temporarily unavailable.');
            }

            try {
                $verification = $this->revalidateClaim($claimHash);

                if (! $verification instanceof VoteVerification) {
                    return;
                }

                Mail::mailer($mailer)
                    ->to($this->normalizedEmail)
                    ->send(new VotingVerificationCode(
                        $this->code,
                        max(1, (int) ceil(CarbonImmutable::now('UTC')->diffInMinutes($verification->expires_at))),
                        $this->isBetaVerification($verification),
                    ));
            } catch (Throwable) {
                throw new VerificationDeliveryException('Verification email delivery failed.');
            } finally {
                $this->releaseClaim($claimHash);
            }
        } finally {
            $lock->release();
        }
    }

    public function retryUntil(): DateTimeInterface
    {
        $verification = VoteVerification::query()
            ->where('public_id', $this->verificationPublicId)
            ->first(['expires_at']);

        return $verification?->expires_at instanceof DateTimeInterface
            ? $verification->expires_at
            : CarbonImmutable::now('UTC');
    }

    /**
     * @return true A new claim was acquired.
     * @return false Another nonexpired claim owns this generation.
     * @return null The delivery is no longer current.
     */
    private function acquireClaim(string $claimHash, int $claimTtl): ?bool
    {
        return DB::transaction(function () use ($claimHash, $claimTtl): ?bool {
            $verification = $this->lockedVerification();

            if (! $this->isCurrentDelivery($verification)) {
                return null;
            }

            $now = CarbonImmutable::now('UTC');

            if (
                $verification->delivery_claim_token !== null
                && $verification->delivery_claimed_at !== null
                && $now->lessThan($verification->delivery_claimed_at->addSeconds($claimTtl))
            ) {
                return false;
            }

            $verification->forceFill([
                'delivery_claim_token' => $claimHash,
                'delivery_claimed_at' => $now,
            ])->save();

            return true;
        }, 3);
    }

    private function revalidateClaim(string $claimHash): ?VoteVerification
    {
        return DB::transaction(function () use ($claimHash): ?VoteVerification {
            $verification = $this->lockedVerification();

            if (
                ! $this->isCurrentDelivery($verification)
                || $verification->delivery_claim_token === null
                || ! hash_equals($verification->delivery_claim_token, $claimHash)
            ) {
                return null;
            }

            return $verification;
        }, 3);
    }

    private function releaseClaim(string $claimHash): void
    {
        VoteVerification::query()
            ->where('public_id', $this->verificationPublicId)
            ->where('delivery_claim_token', $claimHash)
            ->update([
                'delivery_claim_token' => null,
                'delivery_claimed_at' => null,
            ]);
    }

    private function lockedVerification(): ?VoteVerification
    {
        return VoteVerification::query()
            ->where('public_id', $this->verificationPublicId)
            ->lockForUpdate()
            ->first([
                'id',
                'voting_window_id',
                'public_id',
                'email_encrypted',
                'code_hash',
                'code_generation',
                'expires_at',
                'verified_at',
                'used_at',
                'delivery_claim_token',
                'delivery_claimed_at',
            ]);
    }

    private function isBetaVerification(VoteVerification $verification): bool
    {
        return VotingWindow::query()
            ->whereKey($verification->voting_window_id)
            ->where('event_key', 'talenton-2026-beta')
            ->exists();
    }

    private function isCurrentDelivery(?VoteVerification $verification): bool
    {
        return $verification instanceof VoteVerification
            && $verification->email_encrypted !== null
            && hash_equals($verification->email_encrypted, $this->normalizedEmail)
            && $verification->code_hash !== null
            && $verification->code_generation === $this->deliveryVersion
            && $verification->verified_at === null
            && $verification->used_at === null
            && CarbonImmutable::now('UTC')->lessThan($verification->expires_at)
            && Hash::check($this->code, $verification->code_hash);
    }
}
