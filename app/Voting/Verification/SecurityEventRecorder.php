<?php

namespace App\Voting\Verification;

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\VotingWindow;

final class SecurityEventRecorder
{
    /**
     * @param  array{generation?: int, reason?: string, signal?: string}  $metadata
     */
    public function record(
        SecurityEventType $type,
        ?string $publicId = null,
        ?string $emailHash = null,
        ?string $ipHash = null,
        array $metadata = [],
        ?int $votingWindowId = null,
        ?int $actorUserId = null,
    ): void {
        $allowed = array_intersect_key($metadata, array_flip(['generation', 'reason', 'signal']));

        SecurityEvent::query()->create([
            'voting_window_id' => $votingWindowId,
            'actor_user_id' => $actorUserId,
            'event_type' => $type,
            'verification_public_id' => $publicId,
            'email_hash' => $emailHash,
            'ip_hash' => $ipHash,
            'metadata' => $allowed === [] ? null : $allowed,
        ]);
    }

    public function recordWindowUpdated(VotingWindow $window, int $actorUserId): void
    {
        SecurityEvent::query()->create([
            'voting_window_id' => $window->id,
            'actor_user_id' => $actorUserId,
            'event_type' => SecurityEventType::VotingWindowUpdated,
            'metadata' => [
                'opens_at_utc' => $window->opens_at?->toIso8601String(),
                'closes_at_utc' => $window->closes_at?->toIso8601String(),
            ],
        ]);
    }

    public function recordVoteExported(VotingWindow $window, int $actorUserId): void
    {
        SecurityEvent::query()->create([
            'voting_window_id' => $window->id,
            'actor_user_id' => $actorUserId,
            'event_type' => SecurityEventType::VoteExported,
        ]);
    }

    public function recordPopularVoteResultUnpublished(VotingWindow $window, int $actorUserId): void
    {
        SecurityEvent::query()->create([
            'voting_window_id' => $window->id,
            'actor_user_id' => $actorUserId,
            'event_type' => SecurityEventType::PopularVoteResultUnpublished,
        ]);
    }
}
