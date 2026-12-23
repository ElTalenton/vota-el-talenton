<?php

use App\Enums\PopularVoteResultStatus;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\RegistrationsPanel;
use App\Livewire\Admin\VotingWindowForm;
use App\Livewire\VotePage;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\User;
use App\Models\VotingWindow;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function archiveResult(User $actor, bool $published = true, int $total = 4032): PopularVoteResult
{
    $window = VotingWindow::query()->create([
        'event_key' => config('voting.window.event_key'),
        'opens_at' => now()->subHours(2),
        'closes_at' => now()->subHour(),
        'timezone' => 'Atlantic/Canary',
    ]);
    $first = Project::factory()->create(['display_order' => 2, 'project_name' => 'Nombre actual']);
    $second = Project::factory()->create(['display_order' => 1]);
    $result = PopularVoteResult::query()->create([
        'voting_window_id' => $window->id,
        'winner_project_id' => $first->id,
        'status' => PopularVoteResultStatus::Decided,
        'total_valid_votes' => $total,
        'window_closed_at' => $window->closes_at,
        'computed_at' => $window->closes_at,
        'computed_by_user_id' => $actor->id,
        'is_published' => $published,
        'published_at' => $published ? now() : null,
        'published_by_user_id' => $published ? $actor->id : null,
    ]);

    foreach ([[$first, 'Nombre oficial', 3024], [$second, 'Segunda candidatura', 1008]] as [$project, $name, $votes]) {
        $result->entries()->create([
            'project_id' => $project->id,
            'vote_count' => $votes,
            'project_name_snapshot' => $name,
            'team_name_snapshot' => 'Equipo archivado',
            'island_snapshot' => 'Isla archivada',
            'slug_snapshot' => $project->slug,
        ]);
    }

    return $result;
}

it('shows and exports only the published archive aggregate without writing export events', function () {
    config(['app.vota_results_read_only' => true]);
    $admin = User::factory()->create(['is_admin' => true]);
    archiveResult($admin);

    $this->actingAs($admin)->get('/admin')->assertOk()
        ->assertSee('4032')
        ->assertSee('Nombre oficial')
        ->assertDontSee('Nombre actual')
        ->assertDontSee('Señales operativas')
        ->assertDontSee('Sin votos todavía')
        ->assertDontSee('Probar resultados en beta')
        ->assertDontSee('Configuración de la ventana')
        ->assertDontSee('wire:click="unpublishPopularResult"', false)
        ->assertDontSee('wire:click="publishFinalWinner"', false);

    $response = $this->post(route('admin.votes.export'))->assertOk();
    expect($response->streamedContent())->toContain('3024,75.0,4032', '1008,25.0,4032')
        ->not->toContain('Nombre actual');
    expect(DB::table('security_events')->count())->toBe(0)
        ->and(DB::table('votes')->count())->toBe(0);
});

it('reports an unavailable archive and refuses export if the official snapshot is unpublished', function () {
    config(['app.vota_results_read_only' => true]);
    $admin = User::factory()->create(['is_admin' => true]);
    archiveResult($admin, published: false);

    $this->actingAs($admin)->get('/admin')->assertOk()
        ->assertSee('No hay un resultado oficial disponible para el archivo.')
        ->assertDontSee('Descargar CSV agregado')
        ->assertDontSee('4032');
    $this->post(route('admin.votes.export'))->assertConflict();
});

it('does not replace inconsistent archive entries with a new count or a raw vote fallback', function () {
    config(['app.vota_results_read_only' => true]);
    $admin = User::factory()->create(['is_admin' => true]);
    archiveResult($admin, total: 999);

    $this->actingAs($admin)->get('/admin')->assertOk()
        ->assertSee('No hay un resultado oficial disponible para el archivo.')
        ->assertDontSee('Nombre oficial');
    $this->post(route('admin.votes.export'))->assertConflict();
});

it('still serves the public archive but forbids verification and vote submission actions', function () {
    config(['app.vota_results_read_only' => true]);
    $admin = User::factory()->create(['is_admin' => true]);
    archiveResult($admin);

    $this->get('/')->assertOk();
    $this->get('/votar')->assertOk()->assertSee('Votación cerrada');

    foreach (['submitEmail', 'resendCode', 'submitCode', 'confirmVote'] as $action) {
        Livewire::test(VotePage::class)->call($action)->assertForbidden();
    }

    expect(DB::table('votes')->count())->toBe(0)
        ->and(DB::table('vote_verifications')->count())->toBe(0);
});

it('rejects legacy admin mutations and direct beta or registration access in archive mode', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $result = archiveResult($admin);
    $this->actingAs($admin);
    $dashboards = [];
    foreach (['calculatePopularResult', 'publishPopularResult', 'unpublishPopularResult', 'publishFinalWinner', 'unpublishFinalWinner'] as $action) {
        $dashboards[$action] = Livewire::test(Dashboard::class);
    }
    $window = Livewire::test(VotingWindowForm::class);
    $registrations = Livewire::test(RegistrationsPanel::class);
    config(['app.vota_results_read_only' => true]);

    foreach ($dashboards as $action => $dashboard) {
        $dashboard->call($action)->assertForbidden();
    }
    $window->call('save')->assertForbidden();
    $registrations->call('deleteRegistration', 1)->assertForbidden();
    $this->get('/admin/beta')->assertForbidden();
    $this->get('/beta')->assertForbidden();
    $this->get('/admin/inscripciones')->assertForbidden();
    $this->post(route('admin.registrations.export'))->assertForbidden();
    $this->get('/settings/profile')->assertForbidden();

    expect($result->refresh()->is_published)->toBeTrue();
});
