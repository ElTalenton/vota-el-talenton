<?php

namespace App\Voting\Results;

use App\Enums\PopularVoteResultStatus;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PublishPopularVoteResult
{
    public function __construct(private readonly ResultPublicationAuditor $auditor) {}

    public function execute(PopularVoteResult $result, User $actor): PopularVoteResult
    {
        return DB::transaction(function () use ($result, $actor): PopularVoteResult {
            $lockedResult = PopularVoteResult::query()
                ->whereKey($result->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedResult->is_published) {
                return $lockedResult;
            }

            if (
                $lockedResult->status !== PopularVoteResultStatus::Decided
                || $lockedResult->winner_project_id === null
            ) {
                throw new PopularVoteResultPublicationException('Only a decided popular vote result can be published.');
            }

            $winner = Project::query()
                ->whereKey($lockedResult->winner_project_id)
                ->lockForUpdate()
                ->first();

            if (! $winner instanceof Project || ! $winner->is_published) {
                throw new PopularVoteResultPublicationException('The popular-vote winner is not publicly available.');
            }

            $lockedResult->forceFill([
                'is_published' => true,
                'published_at' => CarbonImmutable::now('UTC'),
                'published_by_user_id' => $actor->id,
            ])->save();
            $this->auditor->recordPopular($lockedResult, 'published', $actor->id);

            return $lockedResult->fresh();
        }, 3);
    }
}
