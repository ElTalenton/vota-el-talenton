<?php

namespace App\Voting\Results;

use App\Models\PopularVoteResult;
use App\Models\User;
use App\Voting\Verification\SecurityEventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class UnpublishPopularVoteResult
{
    public function __construct(
        private readonly SecurityEventRecorder $events,
        private readonly ResultPublicationAuditor $auditor,
    ) {}

    public function execute(PopularVoteResult $result, User $actor): PopularVoteResult
    {
        return DB::transaction(function () use ($result, $actor): PopularVoteResult {
            $lockedResult = PopularVoteResult::query()
                ->whereKey($result->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedResult->is_published) {
                return $lockedResult;
            }

            $attributes = [
                'is_published' => false,
                'published_at' => null,
                'published_by_user_id' => null,
            ];

            if (Schema::hasColumn('popular_vote_results', 'unpublished_at')) {
                $attributes['unpublished_at'] = now('UTC');
                $attributes['unpublished_by_user_id'] = $actor->id;
            }

            $lockedResult->forceFill($attributes)->save();

            $this->events->recordPopularVoteResultUnpublished(
                $lockedResult->votingWindow,
                $actor->id,
            );
            $this->auditor->recordPopular($lockedResult, 'unpublished', $actor->id);

            return $lockedResult->fresh();
        }, 3);
    }
}
