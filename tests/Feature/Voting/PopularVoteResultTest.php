<?php

use App\Enums\PopularVoteResultStatus;
use App\Enums\SecurityEventType;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\ResultPublicationAudit;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Results\CalculatePopularVoteResult;
use App\Voting\Results\PopularVoteResultCalculationException;
use App\Voting\Results\PopularVoteResultPublicationException;
use App\Voting\Results\PublishPopularVoteResult;
use App\Voting\Results\UnpublishPopularVoteResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-08-31 18:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('persists an empty closed-window result with no winner or entries', function () {
    $window = popularResultWindow();
    $actor = User::factory()->create();

    $result = app(CalculatePopularVoteResult::class)->execute($window, $actor);

    expect($result->status)->toBe(PopularVoteResultStatus::Empty)
        ->and($result->winner_project_id)->toBeNull()
        ->and($result->total_valid_votes)->toBe(0)
        ->and($result->computed_by_user_id)->toBe($actor->id)
        ->and($result->window_closed_at?->toIso8601String())->toBe('2026-08-31T17:00:00+00:00')
        ->and($result->entries)->toHaveCount(0);
});

it('persists the uniquely winning project and immutable identity snapshot from exact-window votes', function () {
    $window = popularResultWindow();
    $otherWindow = popularResultWindow('popular-results-other-window');
    $actor = User::factory()->create();
    $winner = popularResultProject('winner-project', 1, ['is_published' => false]);
    $runnerUp = popularResultProject('runner-up-project', 2);

    popularResultVote($window, $winner, 'winner-1');
    popularResultVote($window, $winner, 'winner-2');
    popularResultVote($window, $runnerUp, 'runner-up-1');
    popularResultVote($otherWindow, $runnerUp, 'other-window', '2030-01-01 00:00:00 UTC');

    $result = app(CalculatePopularVoteResult::class)->execute($window, $actor)->fresh(['entries']);
    $entry = $result->entries->sole('project_id', $winner->id);

    expect($result->status)->toBe(PopularVoteResultStatus::Decided)
        ->and($result->winner_project_id)->toBe($winner->id)
        ->and($result->total_valid_votes)->toBe(3)
        ->and($entry->vote_count)->toBe(2)
        ->and($entry->project_name_snapshot)->toBe($winner->project_name)
        ->and($entry->team_name_snapshot)->toBe($winner->team_name)
        ->and($entry->island_snapshot)->toBe($winner->island)
        ->and($entry->slug_snapshot)->toBe($winner->slug)
        ->and($result->entries)->toHaveCount(2);
});

it('records a single valid vote as a decided result', function () {
    $window = popularResultWindow();
    $actor = User::factory()->create();
    $project = popularResultProject('single-vote-project', 1);

    popularResultVote($window, $project, 'single-vote');

    $result = app(CalculatePopularVoteResult::class)->execute($window, $actor);

    expect($result->status)->toBe(PopularVoteResultStatus::Decided)
        ->and($result->winner_project_id)->toBe($project->id)
        ->and($result->total_valid_votes)->toBe(1)
        ->and($result->entries->sole()->vote_count)->toBe(1);
});

it('records every project sharing the maximum as tied', function (int $projectsInTie) {
    $window = popularResultWindow('popular-results-tie-'.$projectsInTie);
    $actor = User::factory()->create();

    foreach (range(1, $projectsInTie) as $index) {
        $project = popularResultProject('tie-'.$projectsInTie.'-'.$index, $index);
        popularResultVote($window, $project, 'tie-'.$projectsInTie.'-'.$index.'-a');
        popularResultVote($window, $project, 'tie-'.$projectsInTie.'-'.$index.'-b');
    }

    $result = app(CalculatePopularVoteResult::class)->execute($window, $actor);

    expect($result->status)->toBe(PopularVoteResultStatus::Tied)
        ->and($result->winner_project_id)->toBeNull()
        ->and($result->total_valid_votes)->toBe($projectsInTie * 2)
        ->and($result->entries)->toHaveCount($projectsInTie)
        ->and($result->entries->every(fn ($entry) => $entry->vote_count === 2))->toBeTrue();
})->with([2, 3]);

it('rejects calculation before a window has closed', function () {
    $window = popularResultWindow('popular-results-open', '2026-08-31 19:00:00 UTC');
    $actor = User::factory()->create();

    expect(fn () => app(CalculatePopularVoteResult::class)->execute($window, $actor))
        ->toThrow(PopularVoteResultCalculationException::class)
        ->and(PopularVoteResult::query()->count())->toBe(0);
});

it('returns the original snapshot when calculation is repeated', function () {
    $window = popularResultWindow();
    $actor = User::factory()->create();
    $firstProject = popularResultProject('idempotent-first', 1);
    $secondProject = popularResultProject('idempotent-second', 2);
    popularResultVote($window, $firstProject, 'idempotent-first-vote');

    $first = app(CalculatePopularVoteResult::class)->execute($window, $actor);
    popularResultVote($window, $secondProject, 'late-vote');
    $second = app(CalculatePopularVoteResult::class)->execute($window, $actor)->fresh(['entries']);

    expect($second->is($first))->toBeTrue()
        ->and($second->total_valid_votes)->toBe(1)
        ->and($second->winner_project_id)->toBe($firstProject->id)
        ->and($second->entries)->toHaveCount(1);
});

it('only publishes a decided result whose winner remains published and allows unpublishing it', function () {
    $window = popularResultWindow();
    $actor = User::factory()->create();
    $winner = popularResultProject('publish-winner', 1);
    popularResultVote($window, $winner, 'publish-winner-vote');
    $result = app(CalculatePopularVoteResult::class)->execute($window, $actor);

    $published = app(PublishPopularVoteResult::class)->execute($result, $actor);
    $unpublished = app(UnpublishPopularVoteResult::class)->execute($published, $actor);
    $event = SecurityEvent::query()->sole();

    expect($published->is_published)->toBeTrue()
        ->and($published->published_by_user_id)->toBe($actor->id)
        ->and($published->published_at)->not->toBeNull()
        ->and($unpublished->is_published)->toBeFalse()
        ->and($unpublished->published_by_user_id)->toBeNull()
        ->and($unpublished->published_at)->toBeNull()
        ->and($event->event_type)->toBe(SecurityEventType::PopularVoteResultUnpublished)
        ->and($event->voting_window_id)->toBe($window->id)
        ->and($event->actor_user_id)->toBe($actor->id)
        ->and($event->metadata)->toBeNull();
});

it('persists every popular publication transition outside the purgable security-event stream', function () {
    $window = popularResultWindow('popular-results-publication-audit');
    $actor = User::factory()->create();
    $winner = popularResultProject('popular-publication-audit-winner', 1);
    popularResultVote($window, $winner, 'popular-publication-audit-vote');
    $result = app(CalculatePopularVoteResult::class)->execute($window, $actor);

    app(PublishPopularVoteResult::class)->execute($result, $actor);
    app(UnpublishPopularVoteResult::class)->execute($result, $actor);
    app(PublishPopularVoteResult::class)->execute($result, $actor);
    $unpublished = app(UnpublishPopularVoteResult::class)->execute($result, $actor);

    expect($unpublished->unpublished_at)->not->toBeNull()
        ->and($unpublished->unpublished_by_user_id)->toBe($actor->id)
        ->and(ResultPublicationAudit::query()->orderBy('id')->pluck('action')->all())
        ->toBe(['published', 'unpublished', 'published', 'unpublished']);
});

it('refuses publication for a tied or empty snapshot and when its winner is no longer public', function () {
    $actor = User::factory()->create();
    $empty = app(CalculatePopularVoteResult::class)->execute(popularResultWindow('popular-results-empty-publish'), $actor);

    expect(fn () => app(PublishPopularVoteResult::class)->execute($empty, $actor))
        ->toThrow(PopularVoteResultPublicationException::class);

    $window = popularResultWindow('popular-results-unpublished-winner');
    $winner = popularResultProject('unpublished-winner', 1);
    popularResultVote($window, $winner, 'unpublished-winner-vote');
    $decided = app(CalculatePopularVoteResult::class)->execute($window, $actor);
    $winner->update(['is_published' => false]);

    expect(fn () => app(PublishPopularVoteResult::class)->execute($decided, $actor))
        ->toThrow(PopularVoteResultPublicationException::class);
});

it('rejects incoherent popular-result state through the query builder', function () {
    $window = popularResultWindow();
    $actor = User::factory()->create();
    $project = popularResultProject('invalid-state-project', 1);

    expect(fn () => DB::table('popular_vote_results')->insert([
        ...popularResultSnapshotAttributes($window, $actor, $project),
        'status' => PopularVoteResultStatus::Tied->value,
        'winner_project_id' => $project->id,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('popular_vote_results')->insert([
        ...popularResultSnapshotAttributes($window, $actor, $project),
        'status' => PopularVoteResultStatus::Decided->value,
        'is_published' => true,
        'published_at' => null,
        'published_by_user_id' => null,
    ]))->toThrow(QueryException::class);
});

it('rejects query-builder mutation and deletion of calculated snapshots and entries', function () {
    $actor = User::factory()->create();
    $empty = app(CalculatePopularVoteResult::class)->execute(popularResultWindow('immutable-empty'), $actor);
    $window = popularResultWindow('immutable-entry');
    $project = popularResultProject('immutable-entry-project', 1);
    popularResultVote($window, $project, 'immutable-entry-vote');
    $decided = app(CalculatePopularVoteResult::class)->execute($window, $actor);
    $entry = $decided->entries->sole();

    expect(fn () => DB::table('popular_vote_results')
        ->where('id', $decided->id)
        ->update(['total_valid_votes' => 999]))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('popular_vote_results')->where('id', $empty->id)->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('popular_vote_result_entries')
            ->where('id', $entry->id)
            ->update(['vote_count' => 999]))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('popular_vote_result_entries')->where('id', $entry->id)->delete())
        ->toThrow(QueryException::class);
});

/** @return array<string, mixed> */
function popularResultSnapshotAttributes(VotingWindow $window, User $actor, Project $project): array
{
    return [
        'voting_window_id' => $window->id,
        'status' => PopularVoteResultStatus::Decided->value,
        'winner_project_id' => $project->id,
        'total_valid_votes' => 1,
        'window_closed_at' => CarbonImmutable::parse('2026-08-31 17:00:00 UTC'),
        'computed_at' => CarbonImmutable::now('UTC'),
        'computed_by_user_id' => $actor->id,
        'is_published' => false,
        'published_at' => null,
        'published_by_user_id' => null,
        'created_at' => CarbonImmutable::now('UTC'),
        'updated_at' => CarbonImmutable::now('UTC'),
    ];
}

function popularResultWindow(
    string $eventKey = 'popular-results-window',
    string $closesAt = '2026-08-31 17:00:00 UTC',
): VotingWindow {
    return VotingWindow::query()->create([
        'event_key' => $eventKey,
        'opens_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse($closesAt),
        'timezone' => 'Atlantic/Canary',
    ]);
}

/** @param array<string, mixed> $attributes */
function popularResultProject(string $slug, int $displayOrder, array $attributes = []): Project
{
    return Project::factory()->create([
        'slug' => $slug,
        'display_order' => $displayOrder,
        'project_name' => 'Project '.$slug,
        'team_name' => 'Team '.$slug,
        'island' => 'Island '.$slug,
        ...$attributes,
    ]);
}

function popularResultVote(
    VotingWindow $window,
    Project $project,
    string $identity,
    string $createdAt = '2026-08-31 16:30:00 UTC',
): Vote {
    $hash = hash('sha256', $identity);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $hash,
        'expires_at' => CarbonImmutable::parse('2026-08-31 20:00:00 UTC'),
        'verified_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'used_at' => CarbonImmutable::parse($createdAt),
        'last_sent_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'active_slot' => null,
    ]);
    $vote = Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => $hash,
        'verification_id' => $verification->id,
    ]);
    $vote->forceFill(['created_at' => CarbonImmutable::parse($createdAt)])->save();

    return $vote;
}
