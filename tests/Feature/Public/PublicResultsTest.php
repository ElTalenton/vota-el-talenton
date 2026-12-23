<?php

use App\Enums\PopularVoteResultStatus;
use App\Livewire\HomePage;
use App\Models\PopularVoteResult;
use App\Models\PopularVoteResultEntry;
use App\Models\Project;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Results\PublishFinalEventResult;
use App\Voting\Results\PublishPopularVoteResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    config(['voting.window.event_key' => 'talenton-2026']);
    CarbonImmutable::setTestNow('2026-08-31 18:00:00 UTC');
    Storage::fake('public');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('keeps a closed unpublished result neutral and removes every vote call to action', function () {
    $window = publicResultWindow();
    $project = publicResultProject('closed-neutral-project', 1);
    $actor = User::factory()->create(['is_admin' => true]);
    publicResultSnapshot($window, $project, $actor);

    $this->get('/')
        ->assertOk()
        ->assertSee('El plazo ha terminado')
        ->assertDontSee('Ganador del voto popular')
        ->assertDontSee('Ganador definitivo')
        ->assertDontSee('Votar este')
        ->assertDontSee('Ir a votar');

    $this->get('/?preview_results=1')
        ->assertOk()
        ->assertDontSee('PREVISUALIZACIÓN BETA')
        ->assertDontSee('Resultado del voto popular');

    $this->get('/proyectos/'.$project->slug)
        ->assertOk()
        ->assertDontSee('Votar por este proyecto');
});

it('renders the complete published popular distribution and winner score without exposing raw counts', function () {
    $window = publicResultWindow('talenton-2026-popular-public');
    config(['voting.window.event_key' => $window->event_key]);
    $counts = [60, 17, 6, 6, 4, 3, 2, 1, 1];
    $projects = collect($counts)->map(fn (int $count, int $index): Project => publicResultProject(
        'popular-public-project-'.($index + 1),
        $index + 1,
    ));
    $winner = $projects->first();
    $actor = User::factory()->create(['is_admin' => true]);
    $popular = publicResultSnapshot($window, $winner, $actor, array_sum($counts));

    foreach ($projects as $index => $project) {
        publicResultEntry($popular, $project, $counts[$index]);
    }

    app(PublishPopularVoteResult::class)->execute($popular, $actor);

    $response = $this->get('/')->assertOk();
    $response
        ->assertSee('Resultado del voto popular')
        ->assertSee('Ganador del voto popular')
        ->assertSee($winner->project_name)
        ->assertSee($winner->team_name)
        ->assertSee($winner->island)
        ->assertSee('/proyectos/'.$winner->slug, false)
        ->assertSee('60,0 %')
        ->assertSee('17,0 %')
        ->assertSee('1,0 %')
        ->assertSee('30,00 puntos sobre 30')
        ->assertSeeInOrder($projects->pluck('project_name')->all())
        ->assertDontSee('vote_count', false)
        ->assertDontSee('total_valid_votes', false)
        ->assertDontSee('validVotes', false);

    $component = Livewire::test(HomePage::class);
    $payload = $component->html().json_encode($component->snapshot, JSON_THROW_ON_ERROR);

    expect($payload)
        ->not->toContain('vote_count')
        ->not->toContain('total_valid_votes')
        ->not->toContain('validVotes');
});

it('renders the popular result before the separately published China winner', function () {
    $window = publicResultWindow('talenton-2026-final-public');
    config(['voting.window.event_key' => $window->event_key]);
    $popularWinner = publicResultProject('final-popular-winner', 1);
    $finalWinner = publicResultProject('final-event-winner', 2);
    $actor = User::factory()->create(['is_admin' => true]);
    $popular = publicResultSnapshot($window, $popularWinner, $actor, 3);
    publicResultEntry($popular, $popularWinner, 2);
    publicResultEntry($popular, $finalWinner, 1);
    app(PublishPopularVoteResult::class)->execute($popular, $actor);
    app(PublishFinalEventResult::class)->execute($window->event_key, $finalWinner, $popular, $actor);

    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder(['Resultado del voto popular', 'Ganador del voto popular', 'Ganador del viaje a China'])
        ->assertSee($finalWinner->project_name)
        ->assertSee($popularWinner->project_name)
        ->assertSee('Conocer el proyecto')
        ->assertDontSee('vote_count', false)
        ->assertDontSee('total_valid_votes', false)
        ->assertDontSee('validVotes', false);
});

it('renders a published China winner independently from the popular result', function () {
    $window = publicResultWindow('talenton-2026-china-only');
    config(['voting.window.event_key' => $window->event_key]);
    $winner = publicResultProject('china-only-winner', 1);
    $actor = User::factory()->create(['is_admin' => true]);

    app(PublishFinalEventResult::class)->execute($window->event_key, $winner, null, $actor);

    $this->get('/')
        ->assertOk()
        ->assertSee('Ganador del viaje a China')
        ->assertSee($winner->project_name)
        ->assertDontSee('Resultado del voto popular')
        ->assertDontSee('Ganador del voto popular');
});

it('keeps published beta result links inside the authenticated beta context', function () {
    $window = publicResultWindow('talenton-2026-beta');
    $winner = publicResultProject('beta-public-winner', 1);
    $runnerUp = publicResultProject('beta-public-runner-up', 2);
    $actor = User::factory()->create(['is_admin' => true]);
    $popular = publicResultSnapshot($window, $winner, $actor, 3);
    publicResultEntry($popular, $winner, 2);
    publicResultEntry($popular, $runnerUp, 1);
    app(PublishPopularVoteResult::class)->execute($popular, $actor);

    $this->actingAs($actor)
        ->get('/beta')
        ->assertOk()
        ->assertSee('/beta/proyectos/'.$winner->slug, false)
        ->assertDontSee('href="/proyectos/'.$winner->slug.'"', false);
});

function publicResultWindow(string $eventKey = 'talenton-2026'): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $eventKey,
        'opens_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-31 17:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function publicResultProject(string $slug, int $displayOrder): Project
{
    return Project::factory()->create([
        'slug' => $slug,
        'display_order' => $displayOrder,
        'project_name' => 'Project '.$slug,
        'team_name' => 'Team '.$slug,
        'island' => 'Island '.$slug,
        'is_published' => true,
    ]);
}

function publicResultSnapshot(VotingWindow $window, Project $winner, User $actor, int $total = 1): PopularVoteResult
{
    return PopularVoteResult::query()->create([
        'voting_window_id' => $window->id,
        'status' => PopularVoteResultStatus::Decided,
        'winner_project_id' => $winner->id,
        'total_valid_votes' => $total,
        'window_closed_at' => $window->closes_at,
        'computed_at' => CarbonImmutable::now('UTC'),
        'computed_by_user_id' => $actor->id,
        'is_published' => false,
    ]);
}

function publicResultEntry(PopularVoteResult $result, Project $project, int $count): PopularVoteResultEntry
{
    Storage::disk('public')->put('projects/'.$project->slug.'.webp', 'test-image');
    $project->forceFill(['image_path' => 'projects/'.$project->slug.'.webp'])->save();

    return PopularVoteResultEntry::query()->create([
        'popular_vote_result_id' => $result->id,
        'project_id' => $project->id,
        'vote_count' => $count,
        'project_name_snapshot' => $project->project_name,
        'team_name_snapshot' => $project->team_name,
        'island_snapshot' => $project->island,
        'slug_snapshot' => $project->slug,
    ]);
}
