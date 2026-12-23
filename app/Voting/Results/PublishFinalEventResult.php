<?php

namespace App\Voting\Results;

use App\Models\FinalEventResult;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PublishFinalEventResult
{
    public function __construct(private readonly ResultPublicationAuditor $auditor) {}

    public function execute(
        string $eventKey,
        Project $winner,
        ?PopularVoteResult $popularResult,
        User $actor,
    ): FinalEventResult {
        return DB::transaction(function () use ($eventKey, $winner, $popularResult, $actor): FinalEventResult {
            $lockedWinner = Project::query()->whereKey($winner->id)->lockForUpdate()->first();

            if (! $lockedWinner instanceof Project || ! $lockedWinner->is_published) {
                throw new FinalEventResultPublicationException('The final-event winner is not publicly available.');
            }

            if ($popularResult !== null) {
                $popularResult = PopularVoteResult::query()
                    ->with('votingWindow')
                    ->whereKey($popularResult->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($popularResult->votingWindow->event_key !== $eventKey) {
                    throw new FinalEventResultPublicationException('The associated popular result belongs to another event.');
                }
            }

            $existing = FinalEventResult::query()
                ->where('event_key', $eventKey)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof FinalEventResult) {
                if ($existing->winner_project_id !== $lockedWinner->id) {
                    throw new FinalEventResultPublicationException('A different final-event winner is already recorded.');
                }

                if ($existing->is_published) {
                    return $existing;
                }

                $existing->forceFill([
                    'is_published' => true,
                    'published_at' => CarbonImmutable::now('UTC'),
                    'published_by_user_id' => $actor->id,
                ])->save();
                $this->auditor->recordFinal($existing, 'published', $actor->id);

                return $existing->fresh();
            }

            $final = FinalEventResult::query()->create([
                'event_key' => $eventKey,
                'winner_project_id' => $lockedWinner->id,
                'popular_vote_result_id' => $popularResult?->id,
                'project_name_snapshot' => $lockedWinner->project_name,
                'team_name_snapshot' => $lockedWinner->team_name,
                'island_snapshot' => $lockedWinner->island,
                'slug_snapshot' => $lockedWinner->slug,
                'announced_at' => CarbonImmutable::now('UTC'),
                'is_published' => true,
                'published_at' => CarbonImmutable::now('UTC'),
                'published_by_user_id' => $actor->id,
            ]);
            $this->auditor->recordFinal($final, 'published', $actor->id);

            return $final;
        }, 3);
    }
}
