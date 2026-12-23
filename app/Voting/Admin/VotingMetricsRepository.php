<?php

namespace App\Voting\Admin;

use App\Enums\PopularVoteResultStatus;
use App\Enums\SecurityEventType;
use App\Enums\VotingWindowStatus;
use App\Models\PopularVoteResult;
use App\Models\VotingWindow;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class VotingMetricsRepository
{
    public function __construct(
        private readonly VotingWindowService $windowService,
    ) {}

    public function snapshot(?CarbonInterface $capturedAt = null): VotingMetricsSnapshot
    {
        return $this->snapshotForEvent((string) config('voting.window.event_key'), $capturedAt);
    }

    public function snapshotForEvent(string $eventKey, ?CarbonInterface $capturedAt = null): VotingMetricsSnapshot
    {
        $capturedAtUtc = $capturedAt instanceof CarbonInterface
            ? CarbonImmutable::instance($capturedAt)->utc()
            : CarbonImmutable::now('UTC');

        if (config('app.vota_results_read_only')) {
            return $this->archivedSnapshot($eventKey, $capturedAtUtc);
        }

        $window = VotingWindow::query()
            ->where('event_key', $eventKey)
            ->sole();

        $voteRollup = DB::table('votes')
            ->select('project_id')
            ->selectRaw('COUNT(*) AS valid_votes')
            ->selectRaw('MAX(created_at) AS last_vote_at')
            ->where('voting_window_id', $window->id)
            ->groupBy('project_id');

        /** @var Collection<int, object{project_id: int|string, display_order: int|string, project_name: string, team_name: string, island: string, is_published: bool|int|string, valid_votes: int|string, last_vote_at: string|null}> $rows */
        $rows = DB::table('projects as projects')
            ->leftJoinSub($voteRollup, 'vote_rollup', function ($join): void {
                $join->on('vote_rollup.project_id', '=', 'projects.id');
            })
            ->where(function ($query): void {
                $query->where('projects.is_published', true)
                    ->orWhereNotNull('vote_rollup.project_id');
            })
            ->orderBy('projects.display_order')
            ->orderBy('projects.id')
            ->get([
                'projects.id as project_id',
                'projects.display_order',
                'projects.project_name',
                'projects.team_name',
                'projects.island',
                'projects.is_published',
                DB::raw('COALESCE(vote_rollup.valid_votes, 0) AS valid_votes'),
                'vote_rollup.last_vote_at',
            ]);

        $totalValidVotes = $rows->sum(fn (object $row): int => (int) $row->valid_votes);
        $percentageTenths = $this->allocatePercentageTenths($rows->values()->all(), $totalValidVotes);
        $projects = [];
        $lastVoteAtUtc = null;

        foreach ($rows->values() as $index => $row) {
            $lastVoteAt = $row->last_vote_at === null
                ? null
                : CarbonImmutable::parse($row->last_vote_at)->utc();

            if ($lastVoteAt !== null && ($lastVoteAtUtc === null || $lastVoteAt->greaterThan($lastVoteAtUtc))) {
                $lastVoteAtUtc = $lastVoteAt;
            }

            $projects[] = new VotingProjectMetric(
                projectId: (int) $row->project_id,
                displayOrder: (int) $row->display_order,
                projectName: $row->project_name,
                teamName: $row->team_name,
                island: $row->island,
                isPublished: (bool) $row->is_published,
                validVotes: (int) $row->valid_votes,
                percentageTenths: $percentageTenths[$index],
            );
        }

        $operationalPeriodStartsAtUtc = $capturedAtUtc->subDay();
        $eventCounts = DB::table('security_events')
            ->select('event_type')
            ->selectRaw('COUNT(*) AS aggregate_count')
            ->where('voting_window_id', $window->id)
            ->where('created_at', '>=', $this->databaseTimestampBoundary($operationalPeriodStartsAtUtc))
            ->whereIn('event_type', [
                SecurityEventType::VerificationRequested->value,
                SecurityEventType::VerificationFailed->value,
                SecurityEventType::RateLimited->value,
            ])
            ->groupBy('event_type')
            ->pluck('aggregate_count', 'event_type');
        $opensAtUtc = $window->opens_at === null
            ? null
            : CarbonImmutable::instance($window->opens_at)->utc();
        $closesAtUtc = $window->closes_at === null
            ? null
            : CarbonImmutable::instance($window->closes_at)->utc();

        return new VotingMetricsSnapshot(
            windowId: $window->id,
            windowStatus: $this->windowService->status($window, $capturedAtUtc),
            opensAtUtc: $opensAtUtc,
            closesAtUtc: $closesAtUtc,
            timezone: $window->timezone,
            totalValidVotes: $totalValidVotes,
            projects: $projects,
            lastVoteAtUtc: $lastVoteAtUtc,
            verificationRequests: (int) ($eventCounts[SecurityEventType::VerificationRequested->value] ?? 0),
            verificationFailures: (int) ($eventCounts[SecurityEventType::VerificationFailed->value] ?? 0),
            rateLimitedEvents: (int) ($eventCounts[SecurityEventType::RateLimited->value] ?? 0),
            flaggedEvents: null,
            operationalPeriodStartsAtUtc: $operationalPeriodStartsAtUtc,
            capturedAtUtc: $capturedAtUtc,
        );
    }

    private function archivedSnapshot(string $eventKey, CarbonImmutable $capturedAtUtc): VotingMetricsSnapshot
    {
        if ($eventKey !== config('voting.window.event_key')) {
            throw new ArchivedResultsUnavailable(ArchivedResultsUnavailable::MESSAGE);
        }

        $window = VotingWindow::query()->where('event_key', $eventKey)->first();

        if (! $window instanceof VotingWindow
            || $this->windowService->status($window, $capturedAtUtc) !== VotingWindowStatus::Closed) {
            throw new ArchivedResultsUnavailable(ArchivedResultsUnavailable::MESSAGE);
        }

        $result = PopularVoteResult::query()
            ->where('voting_window_id', $window->id)
            ->where('status', PopularVoteResultStatus::Decided->value)
            ->where('is_published', true)
            ->first();

        if (! $result instanceof PopularVoteResult || $result->published_at === null
            || $result->winner_project_id === null || $result->total_valid_votes <= 0) {
            throw new ArchivedResultsUnavailable(ArchivedResultsUnavailable::MESSAGE);
        }

        /** @var Collection<int, object{project_id: int|string, display_order: int|string, project_name: string, team_name: string, island: string, is_published: bool|int|string, valid_votes: int|string}> $rows */
        $rows = DB::table('popular_vote_result_entries as entries')
            ->join('projects', 'projects.id', '=', 'entries.project_id')
            ->where('entries.popular_vote_result_id', $result->id)
            ->orderByDesc('entries.vote_count')
            ->orderBy('projects.display_order')
            ->orderBy('entries.project_id')
            ->get([
                'entries.project_id',
                'projects.display_order',
                'entries.project_name_snapshot as project_name',
                'entries.team_name_snapshot as team_name',
                'entries.island_snapshot as island',
                'projects.is_published',
                'entries.vote_count as valid_votes',
            ]);

        if ($rows->isEmpty()
            || $rows->sum(fn (object $row): int => (int) $row->valid_votes) !== $result->total_valid_votes
            || $rows->contains(fn (object $row): bool => (int) $row->valid_votes < 0)
            || ! $rows->contains(fn (object $row): bool => (int) $row->project_id === $result->winner_project_id)) {
            throw new ArchivedResultsUnavailable(ArchivedResultsUnavailable::MESSAGE);
        }

        $percentageTenths = $this->allocatePercentageTenths($rows->all(), $result->total_valid_votes);
        $projects = [];

        foreach ($rows as $index => $row) {
            $projects[] = new VotingProjectMetric(
                projectId: (int) $row->project_id,
                displayOrder: $index + 1,
                projectName: $row->project_name,
                teamName: $row->team_name,
                island: $row->island,
                isPublished: (bool) $row->is_published,
                validVotes: (int) $row->valid_votes,
                percentageTenths: $percentageTenths[$index],
            );
        }

        return new VotingMetricsSnapshot(
            windowId: $window->id,
            windowStatus: VotingWindowStatus::Closed,
            opensAtUtc: $window->opens_at === null ? null : CarbonImmutable::instance($window->opens_at)->utc(),
            closesAtUtc: $result->window_closed_at->utc(),
            timezone: $window->timezone,
            totalValidVotes: $result->total_valid_votes,
            projects: $projects,
            lastVoteAtUtc: null,
            verificationRequests: null,
            verificationFailures: null,
            rateLimitedEvents: null,
            flaggedEvents: null,
            operationalPeriodStartsAtUtc: null,
            capturedAtUtc: $capturedAtUtc,
            publishedAtUtc: $result->published_at->utc(),
        );
    }

    private function databaseTimestampBoundary(CarbonImmutable $instant): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return $instant->utc()->format('Y-m-d H:i:s.uP');
        }

        return $instant->utc()->toIso8601String();
    }

    /**
     * @param  array<int, object{project_id: int|string, display_order: int|string, valid_votes: int|string}>  $rows
     * @return list<int>
     */
    private function allocatePercentageTenths(array $rows, int $totalValidVotes): array
    {
        if ($totalValidVotes === 0) {
            return array_fill(0, count($rows), 0);
        }

        $allocations = [];

        foreach ($rows as $index => $row) {
            $rawUnits = (int) $row->valid_votes * 1000;
            $allocations[$index] = [
                'units' => intdiv($rawUnits, $totalValidVotes),
                'remainder' => $rawUnits % $totalValidVotes,
                'display_order' => (int) $row->display_order,
                'project_id' => (int) $row->project_id,
            ];
        }

        $remaining = 1000 - array_sum(array_column($allocations, 'units'));
        $priority = array_keys($allocations);
        usort($priority, function (int $left, int $right) use ($allocations): int {
            return $allocations[$right]['remainder'] <=> $allocations[$left]['remainder']
                ?: $allocations[$left]['display_order'] <=> $allocations[$right]['display_order']
                ?: $allocations[$left]['project_id'] <=> $allocations[$right]['project_id'];
        });

        foreach (array_slice($priority, 0, $remaining) as $index) {
            $allocations[$index]['units']++;
        }

        ksort($allocations);

        return array_values(array_map(
            fn (array $allocation): int => $allocation['units'],
            $allocations,
        ));
    }
}
