<?php

namespace App\Voting\Verification;

use App\Enums\SecurityEventType;
use App\Enums\VotingWindowStatus;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\RateLimit\VotingRateLimiter;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final readonly class VerifyVotingCode
{
    public function __construct(
        private VotingRateLimiter $rateLimiter,
        private VotingWindowService $windowService,
        private SecurityEventRecorder $events,
    ) {}

    public function execute(
        VotingWindow $window,
        string $publicId,
        string $flowToken,
        string $code,
    ): VerifyVotingResult {
        $candidate = VoteVerification::query()
            ->where('voting_window_id', $window->id)
            ->where('public_id', $publicId)
            ->first(['id', 'email_hash', 'flow_token_hash']);

        if (
            ! $candidate instanceof VoteVerification
            || $candidate->flow_token_hash === null
            || ! hash_equals($candidate->flow_token_hash, hash('sha256', $flowToken))
        ) {
            return new VerifyVotingResult(VerifyVotingStatus::SessionExpired);
        }

        $limit = $this->rateLimiter->consume(
            'verify',
            $candidate->email_hash,
            $window->event_key === 'talenton-2026-beta' ? $window->id : null,
        );

        if (! $limit->allowed) {
            if ($limit->shouldRecordEvent) {
                $this->events->record(SecurityEventType::RateLimited, $publicId, $candidate->email_hash, null, [
                    'reason' => 'verify',
                    'signal' => $limit->limitedSignal ?? 'unknown',
                ], $window->id);
            }

            return new VerifyVotingResult(VerifyVotingStatus::RateLimited);
        }

        $lockKey = 'voting:delivery:'.hash('sha256', $publicId);
        if ($window->event_key === 'talenton-2026-beta') {
            $lockKey = 'voting:window:'.$window->id.':'.$lockKey;
        }
        $lock = Cache::lock($lockKey, 20);

        if (! $lock->get()) {
            return new VerifyVotingResult(VerifyVotingStatus::WindowUnavailable);
        }

        try {
            return DB::transaction(function () use ($window, $candidate, $publicId, $flowToken, $code): VerifyVotingResult {
                $lockedWindow = VotingWindow::query()->sharedLock()->find($window->id);

                if (! $lockedWindow instanceof VotingWindow || $this->windowService->status($lockedWindow) !== VotingWindowStatus::Open) {
                    return new VerifyVotingResult(VerifyVotingStatus::WindowUnavailable);
                }

                $verification = VoteVerification::query()
                    ->whereKey($candidate->id)
                    ->where('voting_window_id', $lockedWindow->id)
                    ->where('public_id', $publicId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $verification instanceof VoteVerification
                    || $verification->flow_token_hash === null
                    || ! hash_equals($verification->flow_token_hash, hash('sha256', $flowToken))
                ) {
                    return new VerifyVotingResult(VerifyVotingStatus::SessionExpired);
                }

                if ($verification->used_at !== null) {
                    return new VerifyVotingResult(VerifyVotingStatus::SessionExpired);
                }

                if ($verification->verified_at !== null) {
                    return new VerifyVotingResult(VerifyVotingStatus::AlreadyVerified);
                }

                if (CarbonImmutable::now('UTC')->greaterThanOrEqualTo($verification->expires_at)) {
                    return new VerifyVotingResult(VerifyVotingStatus::Expired);
                }

                $maximum = (int) config('voting.verification.max_attempts', 5);

                if ($verification->attempt_count >= $maximum || $verification->code_hash === null) {
                    return new VerifyVotingResult(VerifyVotingStatus::AttemptsExhausted);
                }

                if (! preg_match('/^[0-9]{6}$/', $code) || ! Hash::check($code, $verification->code_hash)) {
                    $attemptCount = min($maximum, $verification->attempt_count + 1);
                    $verification->forceFill([
                        'attempt_count' => $attemptCount,
                        'code_hash' => $attemptCount >= $maximum ? null : $verification->code_hash,
                    ])->save();
                    $this->events->record(SecurityEventType::VerificationFailed, $publicId, $verification->email_hash, null, [
                        'generation' => $verification->code_generation,
                        'reason' => $attemptCount >= $maximum ? 'attempts_exhausted' : 'invalid_code',
                    ], $lockedWindow->id);

                    return new VerifyVotingResult($attemptCount >= $maximum
                        ? VerifyVotingStatus::AttemptsExhausted
                        : VerifyVotingStatus::InvalidCode);
                }

                $verification->forceFill(['verified_at' => CarbonImmutable::now('UTC')])->save();

                if (Vote::query()->where('voting_window_id', $lockedWindow->id)->where('voter_identity_hash', $verification->email_hash)->exists()) {
                    $this->events->record(
                        SecurityEventType::DuplicateVote,
                        $publicId,
                        $verification->email_hash,
                        null,
                        votingWindowId: $lockedWindow->id,
                    );

                    $verification->forceFill([
                        'active_slot' => null,
                        'email_encrypted' => null,
                        'flow_token_hash' => null,
                        'code_hash' => null,
                        'ip_hash' => null,
                        'delivery_claim_token' => null,
                        'delivery_claimed_at' => null,
                    ])->save();

                    return new VerifyVotingResult(VerifyVotingStatus::AlreadyVoted);
                }

                $this->events->record(SecurityEventType::VerificationSucceeded, $publicId, $verification->email_hash, null, [
                    'generation' => $verification->code_generation,
                ], $lockedWindow->id);

                return new VerifyVotingResult(VerifyVotingStatus::Verified);
            }, 3);
        } finally {
            $lock->release();
        }
    }
}
