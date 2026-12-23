<?php

namespace App\Voting\Results;

use App\Enums\PopularVoteResultStatus;
use App\Enums\VotingWindowStatus;
use App\Models\PopularVoteResult;
use App\Models\PopularVoteResultEntry;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final readonly class CalculatePopularVoteResult
{
    public function __construct(private VotingWindowService $windowService) {}

    public function execute(VotingWindow $window, User $actor): PopularVoteResult
    {
        try {
            return DB::transaction(function () use ($window, $actor): PopularVoteResult {
                $lockedWindow = VotingWindow::query()
                    ->whereKey($window->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($this->windowService->status($lockedWindow, CarbonImmutable::now('UTC')) !== VotingWindowStatus::Closed) {
                    throw new PopularVoteResultCalculationException('A popular vote result can only be calculated after the window closes.');
                }

                $existing = PopularVoteResult::query()
                    ->where('voting_window_id', $lockedWindow->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof PopularVoteResult) {
                    return $existing;
                }

                return $this->createSnapshot($lockedWindow, $actor);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = PopularVoteResult::query()
                ->where('voting_window_id', $window->id)
                ->first();

            if ($existing instanceof PopularVoteResult) {
                return $existing;
            }

            throw $exception;
        }
    }

    private function createSnapshot(VotingWindow $window, User $actor): PopularVoteResult
    {
        $rows = DB::table('votes')
            ->join('projects', 'projects.id', '=', 'votes.project_id')
            ->where('votes.voting_window_id', $window->id)
            ->groupBy([
                'votes.project_id',
                'projects.project_name',
                'projects.team_name',
                'projects.island',
                'projects.slug',
            ])
            ->orderByDesc('vote_count')
            ->orderBy('votes.project_id')
            ->get([
                'votes.project_id',
                'projects.project_name',
                'projects.team_name',
                'projects.island',
                'projects.slug',
                DB::raw('count(*) as vote_count'),
            ]);

        $totalValidVotes = $rows->sum(fn (object $row): int => (int) $row->vote_count);
        $maximumVoteCount = $rows->max(fn (object $row): int => (int) $row->vote_count);
        $leaders = $maximumVoteCount === null
            ? collect()
            : $rows->filter(fn (object $row): bool => (int) $row->vote_count === (int) $maximumVoteCount);
        $status = match (true) {
            $totalValidVotes === 0 => PopularVoteResultStatus::Empty,
            $leaders->count() === 1 => PopularVoteResultStatus::Decided,
            default => PopularVoteResultStatus::Tied,
        };
        $winnerProjectId = $status === PopularVoteResultStatus::Decided
            ? (int) $leaders->sole()->project_id
            : null;
        $closedAt = $window->closes_at;

        if ($closedAt === null) {
            throw new PopularVoteResultCalculationException('A closed voting window must have a closing instant.');
        }

        $result = PopularVoteResult::query()->create([
            'voting_window_id' => $window->id,
            'status' => $status,
            'winner_project_id' => $winnerProjectId,
            'total_valid_votes' => $totalValidVotes,
            'window_closed_at' => $closedAt,
            'computed_at' => CarbonImmutable::now('UTC'),
            'computed_by_user_id' => $actor->id,
            'is_published' => false,
        ]);

        PopularVoteResultEntry::query()->insert($rows->map(fn (object $row): array => [
            'popular_vote_result_id' => $result->id,
            'project_id' => (int) $row->project_id,
            'vote_count' => (int) $row->vote_count,
            'project_name_snapshot' => (string) $row->project_name,
            'team_name_snapshot' => (string) $row->team_name,
            'island_snapshot' => (string) $row->island,
            'slug_snapshot' => (string) $row->slug,
        ])->all());

        return $result->fresh(['entries']);
    }
}
