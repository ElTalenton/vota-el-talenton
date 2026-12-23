<?php

use App\Enums\PopularVoteResultStatus;
use App\Models\FinalEventResult;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\ResultPublicationAudit;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Results\FinalEventResultPublicationException;
use App\Voting\Results\PublishFinalEventResult;
use App\Voting\Results\UnpublishFinalEventResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-08-31 18:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('persists the final winner separately without changing its associated popular result', function () {
    $window = finalResultWindow();
    $actor = User::factory()->create(['is_admin' => true]);
    $popularWinner = finalResultProject('popular-winner', 1);
    $finalWinner = finalResultProject('final-winner', 2);
    $popular = finalResultPopularSnapshot($window, $popularWinner, $actor);

    $final = app(PublishFinalEventResult::class)->execute(
        $window->event_key,
        $finalWinner,
        $popular,
        $actor,
    );

    expect($final)->toBeInstanceOf(FinalEventResult::class)
        ->and($final->winner_project_id)->toBe($finalWinner->id)
        ->and($final->popular_vote_result_id)->toBe($popular->id)
        ->and($final->project_name_snapshot)->toBe($finalWinner->project_name)
        ->and($final->team_name_snapshot)->toBe($finalWinner->team_name)
        ->and($final->island_snapshot)->toBe($finalWinner->island)
        ->and($final->slug_snapshot)->toBe($finalWinner->slug)
        ->and($final->is_published)->toBeTrue()
        ->and($final->published_by_user_id)->toBe($actor->id)
        ->and($popular->fresh()->winner_project_id)->toBe($popularWinner->id)
        ->and($popular->fresh()->is_published)->toBeFalse()
        ->and(ResultPublicationAudit::query()->pluck('action')->all())->toBe(['published']);
});

it('keeps an immutable audit trail through repeated final publication changes', function () {
    $window = finalResultWindow('talenton-2026-final-audit');
    $actor = User::factory()->create(['is_admin' => true]);
    $winner = finalResultProject('final-audit-winner', 1);
    $otherWinner = finalResultProject('other-final-audit-winner', 2);

    $published = app(PublishFinalEventResult::class)->execute($window->event_key, $winner, null, $actor);
    $unpublished = app(UnpublishFinalEventResult::class)->execute($published, $actor);
    $republished = app(PublishFinalEventResult::class)->execute($window->event_key, $winner, null, $actor);
    $unpublishedAgain = app(UnpublishFinalEventResult::class)->execute($republished, $actor);

    expect($unpublished->is_published)->toBeFalse()
        ->and($unpublished->unpublished_at)->not->toBeNull()
        ->and($unpublished->unpublished_by_user_id)->toBe($actor->id)
        ->and($unpublishedAgain->is_published)->toBeFalse()
        ->and(ResultPublicationAudit::query()
            ->where('final_event_result_id', $unpublishedAgain->id)
            ->orderBy('id')
            ->pluck('action')
            ->all())
        ->toBe(['published', 'unpublished', 'published', 'unpublished'])
        ->and(ResultPublicationAudit::query()->where('final_event_result_id', $unpublishedAgain->id)->count())->toBe(4);

    expect(fn () => app(PublishFinalEventResult::class)->execute($window->event_key, $otherWinner, null, $actor))
        ->toThrow(FinalEventResultPublicationException::class);
});

it('rejects direct mutation or deletion of the final winner identity', function () {
    $window = finalResultWindow('talenton-2026-final-immutable');
    $actor = User::factory()->create(['is_admin' => true]);
    $winner = finalResultProject('final-immutable-winner', 1);
    $final = app(PublishFinalEventResult::class)->execute($window->event_key, $winner, null, $actor);

    expect(fn () => DB::table('final_event_results')
        ->where('id', $final->id)
        ->update(['project_name_snapshot' => 'Replacement']))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('final_event_results')->where('id', $final->id)->delete())
        ->toThrow(QueryException::class);
});

/** @param array<string, mixed> $attributes */
function finalResultWindow(string $eventKey = 'talenton-2026', array $attributes = []): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $eventKey,
        'opens_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-31 17:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
        ...$attributes,
    ]);
}

function finalResultProject(string $slug, int $displayOrder): Project
{
    $displayOrder = max(10_000, ((int) Project::query()->max('display_order')) + 1);

    return Project::factory()->create([
        'slug' => $slug,
        'display_order' => $displayOrder,
        'project_name' => 'Project '.$slug,
        'team_name' => 'Team '.$slug,
        'island' => 'Island '.$slug,
        'is_published' => true,
    ]);
}

function finalResultPopularSnapshot(VotingWindow $window, Project $winner, User $actor): PopularVoteResult
{
    return PopularVoteResult::query()->create([
        'voting_window_id' => $window->id,
        'status' => PopularVoteResultStatus::Decided,
        'winner_project_id' => $winner->id,
        'total_valid_votes' => 1,
        'window_closed_at' => $window->closes_at,
        'computed_at' => CarbonImmutable::now('UTC'),
        'computed_by_user_id' => $actor->id,
        'is_published' => false,
    ]);
}
