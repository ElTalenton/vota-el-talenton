<?php

namespace App\Voting\Verification;

use App\Enums\SecurityEventType;
use App\Enums\VotingWindowStatus;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Identity\EmailNormalizer;
use App\Voting\Identity\NetworkSignalHasher;
use App\Voting\Identity\VoterIdentityHasher;
use App\Voting\RateLimit\VotingRateLimiter;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final readonly class RequestVerificationCode
{
    public function __construct(
        private EmailNormalizer $normalizer,
        private VoterIdentityHasher $identityHasher,
        private NetworkSignalHasher $signalHasher,
        private VotingRateLimiter $rateLimiter,
        private VotingWindowService $windowService,
        private VerificationCodeGenerator $generator,
        private VerificationCodeSender $sender,
        private SecurityEventRecorder $events,
        private VerificationDeliveryClaim $deliveryClaim,
    ) {}

    public function execute(
        VotingWindow $window,
        string $email,
        ?string $publicId = null,
        ?string $flowToken = null,
    ): RequestVerificationResult {
        if ($this->windowService->status($window) !== VotingWindowStatus::Open) {
            return new RequestVerificationResult(RequestVerificationStatus::WindowUnavailable);
        }

        try {
            $normalizedEmail = $this->normalizer->normalize($email);
        } catch (InvalidArgumentException) {
            return new RequestVerificationResult(RequestVerificationStatus::InvalidEmail);
        }
        $emailHash = $this->identityHasher->hash($normalizedEmail);

        if (($publicId === null) !== ($flowToken === null)) {
            return new RequestVerificationResult(RequestVerificationStatus::SessionExpired);
        }

        $requestSignal = $publicId === null
            ? $emailHash
            : $this->signalHasher->forFlowPurpose('request', (string) $flowToken);
        $limit = $this->rateLimiter->consume('request', $requestSignal, $this->rateLimitScope($window));

        if (! $limit->allowed) {
            if ($limit->shouldRecordEvent) {
                $this->events->record(
                    SecurityEventType::RateLimited,
                    emailHash: $requestSignal,
                    ipHash: null,
                    metadata: [
                        'reason' => 'request',
                        'signal' => $limit->limitedSignal ?? 'unknown',
                    ],
                    votingWindowId: $window->id,
                );
            }

            if ($publicId === null && $flowToken === null && $limit->limitedSignal === 'email') {
                return $this->completeRequest(
                    new RequestVerificationResult(RequestVerificationStatus::Accepted),
                    null,
                    $window,
                    $publicId,
                    $requestSignal,
                    false,
                    null,
                );
            }

            return new RequestVerificationResult(
                RequestVerificationStatus::RateLimited,
                retryAfterSeconds: $limit->retryAfterSeconds,
            );
        }

        $lockKey = $publicId !== null
            ? 'voting:delivery:'.hash('sha256', $publicId)
            : 'voting:verification-flow:'.hash('sha256', $window->id."\0".$emailHash);
        $lockKey = $this->cacheLockKey($window, $lockKey);
        $lock = Cache::lock($lockKey, 20);

        if (! $lock->get()) {
            return new RequestVerificationResult(RequestVerificationStatus::Cooldown);
        }

        try {
            $uniqueRetries = 0;

            while (true) {
                try {
                    $outcome = $this->requestWithinTransaction(
                        $window,
                        $normalizedEmail,
                        $emailHash,
                        $publicId,
                        $flowToken,
                    );

                    break;
                } catch (QueryException $exception) {
                    if ($publicId !== null || ! $this->isActiveSlotConflict($exception) || ++$uniqueRetries >= 3) {
                        throw $exception;
                    }
                }
            }
        } finally {
            $lock->release();
        }

        /** @var RequestVerificationResult $result */
        [$result, $delivery] = $outcome;
        $newFlowRequestSignal = $publicId === null
            && $delivery instanceof VerificationDelivery
            && $result->flowToken !== null
                ? $this->signalHasher->forFlowPurpose('request', $result->flowToken)
                : null;

        return $this->completeRequest(
            $result,
            $delivery,
            $window,
            $publicId,
            $requestSignal,
            $publicId === null,
            $newFlowRequestSignal,
        );
    }

    private function completeRequest(
        RequestVerificationResult $result,
        ?VerificationDelivery $delivery,
        VotingWindow $window,
        ?string $requestedPublicId,
        string $emailSignal,
        bool $refundAllowedInitialEmailHit,
        ?string $newFlowRequestSignal,
    ): RequestVerificationResult {
        try {
            if ($newFlowRequestSignal !== null) {
                $this->primeFlowRequestBudget($newFlowRequestSignal, $this->rateLimitScope($window));
            }

            if ($delivery instanceof VerificationDelivery) {
                $this->sender->send($delivery);
            } elseif ($result->status === RequestVerificationStatus::Accepted) {
                if (
                    $requestedPublicId === null
                    && $result->publicId === null
                    && $result->flowToken === null
                ) {
                    [, $neutralCodeHash] = $this->generateHashedCode();
                    $result = $result->withNeutralCodeHash($neutralCodeHash);
                }

                $this->sender->probeDispatch();
            }
        } catch (Throwable $exception) {
            if ($refundAllowedInitialEmailHit) {
                try {
                    $this->rateLimiter->refundEmailSignal('request', $emailSignal, $this->rateLimitScope($window));
                } catch (Throwable) {
                    // Preserve the normalized delivery failure if cache recovery
                    // becomes unavailable after the request was already charged.
                }
            }

            if ($delivery instanceof VerificationDelivery && $requestedPublicId === null && $result->flowToken !== null) {
                try {
                    $this->abandonFailedInitialDelivery($window, $delivery, $result->flowToken);
                } catch (Throwable) {
                    // Preserve the normalized delivery failure; scheduled retention
                    // remains the fail-safe when exact cleanup is unavailable.
                }
            }

            throw $exception;
        }

        return $result;
    }

    private function primeFlowRequestBudget(string $flowSignal, ?int $votingWindowId): void
    {
        try {
            $decision = $this->rateLimiter->seedEmailSignal('request', $flowSignal, $votingWindowId);
        } catch (Throwable) {
            throw new VerificationDeliveryException('Verification delivery is unavailable.');
        }

        if (! $decision->allowed) {
            throw new VerificationDeliveryException('Verification delivery is unavailable.');
        }
    }

    /** @return array{string, string} */
    private function generateHashedCode(): array
    {
        try {
            $code = $this->generator->generate();

            return [$code, Hash::make($code)];
        } catch (Throwable) {
            throw new VerificationDeliveryException('Verification delivery is unavailable.');
        }
    }

    /**
     * @return array{RequestVerificationResult, VerificationDelivery|null}
     */
    private function requestWithinTransaction(
        VotingWindow $window,
        string $normalizedEmail,
        string $emailHash,
        ?string $publicId,
        ?string $flowToken,
    ): array {
        return DB::transaction(function () use (
            $window,
            $normalizedEmail,
            $emailHash,
            $publicId,
            $flowToken,
        ): array {
            $lockedWindow = VotingWindow::query()->sharedLock()->find($window->id);

            if (! $lockedWindow instanceof VotingWindow || $this->windowService->status($lockedWindow) !== VotingWindowStatus::Open) {
                return [new RequestVerificationResult(RequestVerificationStatus::WindowUnavailable), null];
            }

            $now = CarbonImmutable::now('UTC');
            $verification = $publicId === null
                ? VoteVerification::query()
                    ->where('voting_window_id', $lockedWindow->id)
                    ->where('email_hash', $emailHash)
                    ->where('active_slot', 1)
                    ->lockForUpdate()
                    ->first()
                : VoteVerification::query()
                    ->where('voting_window_id', $lockedWindow->id)
                    ->where('public_id', $publicId)
                    ->where('active_slot', 1)
                    ->lockForUpdate()
                    ->first();

            if (
                $publicId === null
                && $verification instanceof VoteVerification
                && $verification->used_at === null
                && $now->greaterThanOrEqualTo($verification->expires_at)
            ) {
                $verification->forceFill([
                    'active_slot' => null,
                    'email_encrypted' => null,
                    'flow_token_hash' => null,
                    'code_hash' => null,
                    'ip_hash' => null,
                    'delivery_claim_token' => null,
                    'delivery_claimed_at' => null,
                ])->save();
                $verification = null;
            }

            if ($publicId === null && $verification instanceof VoteVerification) {
                return [new RequestVerificationResult(RequestVerificationStatus::Accepted), null];
            }

            if ($publicId !== null && (
                ! $verification instanceof VoteVerification
                || $verification->flow_token_hash === null
                || ! hash_equals($verification->flow_token_hash, hash('sha256', (string) $flowToken))
                || ! hash_equals($verification->email_hash, $emailHash)
                || $verification->verified_at !== null
                || $verification->used_at !== null
            )) {
                return [new RequestVerificationResult(RequestVerificationStatus::SessionExpired), null];
            }

            if ($verification instanceof VoteVerification) {
                $claimRetryAfter = $this->activeClaimRetryAfter($verification, $now);

                if ($claimRetryAfter !== null) {
                    return [new RequestVerificationResult(
                        RequestVerificationStatus::Cooldown,
                        $verification->public_id,
                        (string) $flowToken,
                        $claimRetryAfter,
                    ), null];
                }
            }

            if ($publicId !== null) {
                $cooldown = (int) config('voting.verification.resend_cooldown_seconds', 60);
                $availableAt = $verification->last_sent_at->addSeconds($cooldown);

                if ($now->lessThan($availableAt)) {
                    return [new RequestVerificationResult(
                        RequestVerificationStatus::Cooldown,
                        $verification->public_id,
                        (string) $flowToken,
                        (int) ceil($now->diffInSeconds($availableAt)),
                    ), null];
                }

                $deliveryLimit = $this->rateLimiter->consumeEmailSignal('request', $emailHash, $this->rateLimitScope($lockedWindow));

                if (! $deliveryLimit->allowed) {
                    $this->generateHashedCode();

                    if ($deliveryLimit->shouldRecordEvent) {
                        $this->events->record(
                            SecurityEventType::RateLimited,
                            emailHash: $emailHash,
                            ipHash: null,
                            metadata: [
                                'reason' => 'request',
                                'signal' => $deliveryLimit->limitedSignal ?? 'unknown',
                            ],
                            votingWindowId: $lockedWindow->id,
                        );
                    }

                    $verification->forceFill(['last_sent_at' => $now])->save();

                    return [new RequestVerificationResult(
                        RequestVerificationStatus::Accepted,
                        $verification->public_id,
                        (string) $flowToken,
                    ), null];
                }
            }

            $ttlMinutes = (int) config('voting.verification.ttl_minutes', 10);
            [$code, $codeHash] = $this->generateHashedCode();
            $newFlowToken = $publicId === null ? Str::random(64) : (string) $flowToken;

            if (! $verification instanceof VoteVerification) {
                $verification = VoteVerification::query()->create([
                    'voting_window_id' => $lockedWindow->id,
                    'public_id' => (string) Str::uuid(),
                    'email_hash' => $emailHash,
                    'email_encrypted' => $normalizedEmail,
                    'flow_token_hash' => hash('sha256', $newFlowToken),
                    'code_hash' => $codeHash,
                    'expires_at' => $now->addMinutes($ttlMinutes),
                    'attempt_count' => 0,
                    'resend_count' => 0,
                    'code_generation' => 1,
                    'active_slot' => 1,
                    'last_sent_at' => $now,
                ]);
            } else {
                $verification->forceFill([
                    'email_encrypted' => $normalizedEmail,
                    'flow_token_hash' => hash('sha256', $newFlowToken),
                    'code_hash' => $codeHash,
                    'expires_at' => $now->addMinutes($ttlMinutes),
                    'attempt_count' => 0,
                    'resend_count' => $verification->resend_count + 1,
                    'code_generation' => $verification->code_generation + 1,
                    'delivery_claim_token' => null,
                    'delivery_claimed_at' => null,
                    'last_sent_at' => $now,
                ])->save();
            }

            $this->events->record(
                SecurityEventType::VerificationRequested,
                $verification->public_id,
                $verification->email_hash,
                null,
                ['generation' => $verification->code_generation],
                $lockedWindow->id,
            );

            return [new RequestVerificationResult(
                RequestVerificationStatus::Accepted,
                $verification->public_id,
                $newFlowToken,
            ), new VerificationDelivery(
                $verification->public_id,
                $verification->code_generation,
                $normalizedEmail,
                $code,
                $ttlMinutes * 60,
            )];
        }, 3);
    }

    private function activeClaimRetryAfter(VoteVerification $verification, CarbonImmutable $now): ?int
    {
        if ($verification->delivery_claim_token === null || $verification->delivery_claimed_at === null) {
            return null;
        }

        return $this->deliveryClaim->retryAfterSeconds($verification->delivery_claimed_at, $now);
    }

    private function rateLimitScope(VotingWindow $window): ?int
    {
        return $window->event_key === 'talenton-2026-beta' ? $window->id : null;
    }

    private function cacheLockKey(VotingWindow $window, string $key): string
    {
        return $window->event_key === 'talenton-2026-beta'
            ? 'voting:window:'.$window->id.':'.$key
            : $key;
    }

    private function abandonFailedInitialDelivery(
        VotingWindow $window,
        VerificationDelivery $delivery,
        string $flowToken,
    ): void {
        DB::transaction(function () use ($window, $delivery, $flowToken): void {
            $verification = VoteVerification::query()
                ->where('voting_window_id', $window->id)
                ->where('public_id', $delivery->publicId)
                ->where('active_slot', 1)
                ->where('code_generation', $delivery->generation)
                ->whereNull('verified_at')
                ->whereNull('used_at')
                ->lockForUpdate()
                ->first();

            if (
                ! $verification instanceof VoteVerification
                || $verification->flow_token_hash === null
                || ! hash_equals($verification->flow_token_hash, hash('sha256', $flowToken))
                || $verification->code_hash === null
            ) {
                return;
            }

            $verification->forceFill([
                'active_slot' => null,
                'email_encrypted' => null,
                'flow_token_hash' => null,
                'code_hash' => null,
                'ip_hash' => null,
                'delivery_claim_token' => null,
                'delivery_claimed_at' => null,
            ])->save();
        }, 3);
    }

    private function isActiveSlotConflict(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $message = strtolower($exception->getMessage());

        return in_array($sqlState, ['23000', '23505'], true)
            && (str_contains($message, 'vote_verifications_active_unique') || (
                str_contains($message, 'voting_window_id')
                && str_contains($message, 'email_hash')
                && str_contains($message, 'active_slot')
            ));
    }
}
