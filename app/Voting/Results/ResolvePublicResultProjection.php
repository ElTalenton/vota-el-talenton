<?php

namespace App\Voting\Results;

use App\Enums\PopularVoteResultStatus;
use App\Models\FinalEventResult;
use App\Models\PopularVoteResult;
use App\Models\PopularVoteResultEntry;
use App\Models\Project;
use App\Models\VotingWindow;
use App\Support\PublicMediaUrl;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class ResolvePublicResultProjection
{
    public function execute(?VotingWindow $window): PublicResultProjection
    {
        if (! $window instanceof VotingWindow || ! Schema::hasTable('popular_vote_results')) {
            return new PublicResultProjection(null, null);
        }

        [$popularWinner, $popularEntries, $winnerScore] = $this->popularResult($window);
        $finalWinner = $this->finalWinner($window);

        return new PublicResultProjection(
            popularWinner: $popularWinner,
            finalWinner: $finalWinner,
            popularEntries: $popularEntries,
            popularWinnerScoreHundredths: $winnerScore,
        );
    }

    /**
     * @return array{0: PublicResultWinner|null, 1: list<PublicPopularResultEntry>, 2: int|null}
     */
    private function popularResult(VotingWindow $window): array
    {
        $result = PopularVoteResult::query()
            ->select(['id', 'winner_project_id', 'total_valid_votes', 'status', 'is_published'])
            ->where('voting_window_id', $window->id)
            ->where('status', PopularVoteResultStatus::Decided->value)
            ->where('is_published', true)
            ->first();

        if (! $result instanceof PopularVoteResult || $result->winner_project_id === null) {
            return [null, [], null];
        }

        /** @var EloquentCollection<int, PopularVoteResultEntry> $snapshotEntries */
        $snapshotEntries = PopularVoteResultEntry::query()
            ->where('popular_vote_result_id', $result->id)
            ->get();
        $projects = Project::query()
            ->published()
            ->whereIn('id', $snapshotEntries->pluck('project_id'))
            ->get(['id', 'slug', 'project_name', 'team_name', 'island', 'image_path', 'display_order'])
            ->keyBy('id');

        $snapshotEntries = $snapshotEntries->sort(function (PopularVoteResultEntry $left, PopularVoteResultEntry $right) use ($projects): int {
            $leftProject = $projects->get($left->project_id);
            $rightProject = $projects->get($right->project_id);

            return $right->vote_count <=> $left->vote_count
                ?: ((int) $leftProject?->display_order <=> (int) $rightProject?->display_order)
                ?: ($left->project_id <=> $right->project_id);
        })->values();

        $shares = $this->percentageTenths($snapshotEntries, $result->total_valid_votes, $projects);
        $entries = [];

        foreach ($snapshotEntries as $index => $entry) {
            $project = $projects->get($entry->project_id);

            if (! $project instanceof Project) {
                continue;
            }

            $entries[] = new PublicPopularResultEntry(
                position: $index + 1,
                projectId: $project->id,
                slug: $project->slug,
                projectName: $entry->project_name_snapshot,
                teamName: $entry->team_name_snapshot,
                island: $entry->island_snapshot,
                imageUrl: PublicMediaUrl::resolve($project->image_path),
                shareTenths: $shares[$entry->id] ?? 0,
                isWinner: $project->id === $result->winner_project_id,
            );
        }

        return [
            $this->winnerForProject($result->winner_project_id),
            $entries,
            3000,
        ];
    }

    /**
     * @param  EloquentCollection<int, PopularVoteResultEntry>  $entries
     * @param  Collection<int, Project>  $projects
     * @return array<int, int>
     */
    private function percentageTenths(EloquentCollection $entries, int $total, $projects): array
    {
        if ($total <= 0 || $entries->isEmpty()) {
            return [];
        }

        $allocations = [];

        foreach ($entries as $entry) {
            $project = $projects->get($entry->project_id);
            $rawUnits = $entry->vote_count * 1000;
            $allocations[$entry->id] = [
                'units' => intdiv($rawUnits, $total),
                'remainder' => $rawUnits % $total,
                'display_order' => (int) $project?->display_order,
                'project_id' => $entry->project_id,
            ];
        }

        $remaining = max(0, 1000 - array_sum(array_column($allocations, 'units')));
        $priority = array_keys($allocations);
        usort($priority, function (int $left, int $right) use ($allocations): int {
            return $allocations[$right]['remainder'] <=> $allocations[$left]['remainder']
                ?: $allocations[$left]['display_order'] <=> $allocations[$right]['display_order']
                ?: $allocations[$left]['project_id'] <=> $allocations[$right]['project_id'];
        });

        foreach (array_slice($priority, 0, $remaining) as $entryId) {
            $allocations[$entryId]['units']++;
        }

        return array_map(
            static fn (array $allocation): int => $allocation['units'],
            $allocations,
        );
    }

    private function finalWinner(VotingWindow $window): ?PublicResultWinner
    {
        if (! Schema::hasTable('final_event_results')) {
            return null;
        }

        $result = FinalEventResult::query()
            ->select(['id', 'winner_project_id', 'is_published'])
            ->where('event_key', $window->event_key)
            ->where('is_published', true)
            ->first();

        if (! $result instanceof FinalEventResult) {
            return null;
        }

        return $this->winnerForProject($result->winner_project_id);
    }

    private function winnerForProject(int $projectId): ?PublicResultWinner
    {
        $project = Project::query()
            ->published()
            ->find($projectId, ['id', 'slug', 'project_name', 'team_name', 'island', 'image_path']);

        if (! $project instanceof Project) {
            return null;
        }

        return new PublicResultWinner(
            $project->id,
            $project->slug,
            $project->project_name,
            $project->team_name,
            $project->island,
            PublicMediaUrl::resolve($project->image_path),
        );
    }
}
