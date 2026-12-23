<?php

namespace App\Voting\Casting;

use App\Enums\SecurityEventType;
use App\Enums\VotingWindowStatus;
use App\Models\Project;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Verification\SecurityEventRecorder;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

class CastVote
{
    public function __construct(
        private readonly VotingWindowService $windowService,
        private readonly SecurityEventRecorder $events,
    ) {}

    public function execute(
        VotingWindow $window,
        string $projectSlug,
        string $publicId,
        string $flowToken,
    ): CastVoteResult {
        $candidate = VoteVerification::query()
            ->where('voting_window_id', $window->id)
            ->where('public_id', $publicId)
            ->first(['id', 'voting_window_id']);

        if (! $candidate instanceof VoteVerification) {
            return new CastVoteResult(CastVoteStatus::SessionExpired);
        }

        try {
            return DB::transaction(function () use ($window, $projectSlug, $publicId, $flowToken, $candidate): CastVoteResult {
                // All vote writers acquire the same rows in this exact order.
                $lockedWindow = VotingWindow::query()
                    ->sharedLock()
                    ->find($window->id);
                $lockedProject = Project::query()
                    ->where('slug', $projectSlug)
                    ->sharedLock()
                    ->first();
                $verification = VoteVerification::query()
                    ->whereKey($candidate->id)
                    ->where('voting_window_id', $window->id)
                    ->where('public_id', $publicId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $lockedWindow instanceof VotingWindow
                    || ! $verification instanceof VoteVerification
                    || $verification->flow_token_hash === null
                    || ! hash_equals($verification->flow_token_hash, hash('sha256', $flowToken))
                ) {
                    return new CastVoteResult(CastVoteStatus::SessionExpired);
                }

                $existingVote = Vote::query()
                    ->where('voting_window_id', $lockedWindow->id)
                    ->where('verification_id', $verification->id)
                    ->first(['id', 'project_id']);

                if ($existingVote instanceof Vote && $this->withinIdempotencyGrace($verification)) {
                    return new CastVoteResult(
                        CastVoteStatus::AlreadyRecorded,
                        Project::query()->whereKey($existingVote->project_id)->value('slug'),
                    );
                }

                if ($verification->used_at !== null) {
                    return new CastVoteResult(CastVoteStatus::SessionExpired);
                }

                if (! $lockedProject instanceof Project || ! $lockedProject->is_published) {
                    return new CastVoteResult(CastVoteStatus::ProjectUnavailable);
                }

                if ($verification->verified_at === null) {
                    return new CastVoteResult(CastVoteStatus::VerificationRequired);
                }

                $now = CarbonImmutable::now('UTC');

                if ($now->greaterThanOrEqualTo($verification->expires_at)) {
                    return new CastVoteResult(CastVoteStatus::VerificationExpired);
                }

                // Re-read the two operator-controlled rows under the locks immediately
                // before the insertion that linearizes this vote.
                $lockedWindow->refresh();
                $lockedProject->refresh();

                if (
                    $this->windowService->status($lockedWindow, CarbonImmutable::now('UTC')) !== VotingWindowStatus::Open
                    || ! $lockedProject->is_published
                ) {
                    return new CastVoteResult(
                        $lockedProject->is_published
                            ? CastVoteStatus::WindowUnavailable
                            : CastVoteStatus::ProjectUnavailable,
                    );
                }

                Vote::query()->create([
                    'voting_window_id' => $lockedWindow->id,
                    'project_id' => $lockedProject->id,
                    'voter_identity_hash' => $verification->email_hash,
                    'verification_id' => $verification->id,
                ]);

                $verification->forceFill([
                    'used_at' => CarbonImmutable::now('UTC'),
                    'active_slot' => null,
                    'email_encrypted' => null,
                    'code_hash' => null,
                    'ip_hash' => null,
                    'delivery_claim_token' => null,
                    'delivery_claimed_at' => null,
                ])->save();

                $this->events->record(
                    SecurityEventType::VoteCast,
                    $verification->public_id,
                    $verification->email_hash,
                    votingWindowId: $lockedWindow->id,
                );

                return new CastVoteResult(CastVoteStatus::Recorded, $lockedProject->slug);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isExpectedVoteConstraint($exception)) {
                throw $exception;
            }

            return $this->translateUniqueConflict(
                $window,
                $projectSlug,
                $publicId,
                $flowToken,
                $exception,
            );
        }
    }

    private function withinIdempotencyGrace(VoteVerification $verification): bool
    {
        if ($verification->used_at === null) {
            return true;
        }

        $days = max(0, (int) config('voting.retention.consumed_tombstone_days', 7));

        return $verification->used_at->greaterThanOrEqualTo(CarbonImmutable::now('UTC')->subDays($days));
    }

    private function isExpectedVoteConstraint(UniqueConstraintViolationException $exception): bool
    {
        if (in_array($exception->index, [
            'votes_window_identity_unique',
            'votes_verification_unique',
        ], true)) {
            return true;
        }

        $columns = $exception->columns;
        sort($columns);

        return $columns === ['verification_id']
            || $columns === ['voter_identity_hash', 'voting_window_id'];
    }

    private function translateUniqueConflict(
        VotingWindow $window,
        string $projectSlug,
        string $publicId,
        string $flowToken,
        UniqueConstraintViolationException $original,
    ): CastVoteResult {
        $verification = VoteVerification::query()
            ->where('voting_window_id', $window->id)
            ->where('public_id', $publicId)
            ->first();

        if (
            ! $verification instanceof VoteVerification
            || $verification->flow_token_hash === null
            || ! hash_equals($verification->flow_token_hash, hash('sha256', $flowToken))
            || $verification->verified_at === null
        ) {
            throw $original;
        }

        $sameVerification = Vote::query()
            ->where('voting_window_id', $window->id)
            ->where('verification_id', $verification->id)
            ->first(['id', 'project_id']);

        if ($sameVerification instanceof Vote) {
            $actualSlug = Project::query()->whereKey($sameVerification->project_id)->value('slug');

            if (is_string($actualSlug) && $this->withinIdempotencyGrace($verification)) {
                return new CastVoteResult(CastVoteStatus::AlreadyRecorded, $actualSlug);
            }
        }

        $existingIdentityVote = Vote::query()
            ->where('voting_window_id', $window->id)
            ->where('voter_identity_hash', $verification->email_hash)
            ->exists();

        if (! $existingIdentityVote) {
            throw $original;
        }

        $this->minimizeDuplicate($window, $projectSlug, $verification);
        $this->recordDuplicateSafely($verification);

        return new CastVoteResult(CastVoteStatus::AlreadyVoted, $projectSlug);
    }

    private function recordDuplicateSafely(VoteVerification $verification): void
    {
        try {
            $this->events->record(
                SecurityEventType::DuplicateVote,
                $verification->public_id,
                $verification->email_hash,
                null,
                votingWindowId: $verification->voting_window_id,
            );
        } catch (Throwable) {
            // An expected uniqueness race still has a comprehensible outcome even
            // when the optional audit write is temporarily unavailable.
        }
    }

    private function minimizeDuplicate(
        VotingWindow $window,
        string $projectSlug,
        VoteVerification $candidate,
    ): void {
        DB::transaction(function () use ($window, $projectSlug, $candidate): void {
            VotingWindow::query()->whereKey($window->id)->sharedLock()->first();
            Project::query()->where('slug', $projectSlug)->sharedLock()->first();
            $verification = VoteVerification::query()
                ->whereKey($candidate->id)
                ->where('voting_window_id', $window->id)
                ->lockForUpdate()
                ->first();

            if (! $verification instanceof VoteVerification) {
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
}
