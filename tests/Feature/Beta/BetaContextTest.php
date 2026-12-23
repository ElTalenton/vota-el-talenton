<?php

use App\Livewire\Admin\BetaDashboard;
use App\Models\FinalEventResult;
use App\Models\PopularVoteResult;
use App\Models\PopularVoteResultEntry;
use App\Models\Project;
use App\Models\User;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Livewire\Livewire;

it('keeps beta routes inaccessible without an authenticated administrator', function () {
    $this->get('/beta')->assertRedirect('/login');
    $this->get('/admin/beta')->assertRedirect('/login');

    $user = User::factory()->create(['is_admin' => false]);
    $this->actingAs($user)->get('/beta')->assertForbidden();
    $this->actingAs($user)->get('/admin/beta')->assertForbidden();
});

it('provides an isolated beta administration surface bound to the beta window', function () {
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $admin = User::factory()->create(['is_admin' => true]);
    VotingWindow::query()->create([
        'event_key' => 'talenton-2026',
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    VotingWindow::query()->create([
        'event_key' => 'talenton-2026-beta',
        'opens_at' => CarbonImmutable::parse('2026-08-13 15:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 16:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    Project::factory()->create(['is_published' => true]);

    $this->actingAs($admin)
        ->get('/admin/beta')
        ->assertOk()
        ->assertSee('Administración de resultados · Entorno beta')
        ->assertSee('Cerrada')
        ->assertSee('/beta?preview_results=1', false)
        ->assertDontSee('Configuración de la ventana')
        ->assertHeader('X-Robots-Tag', 'noindex, noarchive, nofollow')
        ->assertHeaderContains('Cache-Control', 'no-store');
});

it('calculates a beta result without creating or changing the real result', function () {
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $admin = User::factory()->create(['is_admin' => true]);
    $real = VotingWindow::query()->create([
        'event_key' => 'talenton-2026',
        'opens_at' => CarbonImmutable::parse('2026-08-13 15:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 16:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    $beta = VotingWindow::query()->create([
        'event_key' => 'talenton-2026-beta',
        'opens_at' => CarbonImmutable::parse('2026-08-13 15:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 16:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    $project = Project::factory()->create(['is_published' => true]);
    betaContextVote($real, $project, 'real-vote');
    betaContextVote($beta, $project, 'beta-vote-one');
    betaContextVote($beta, $project, 'beta-vote-two');

    Livewire::actingAs($admin);
    Livewire::test(BetaDashboard::class)
        ->assertSet('isBeta', true)
        ->assertSet('validVotes', 2)
        ->call('calculatePopularResult')
        ->assertSee('Resultado popular calculado');

    expect(PopularVoteResult::query()->where('voting_window_id', $beta->id)->exists())->toBeTrue()
        ->and(PopularVoteResult::query()->where('voting_window_id', $real->id)->exists())->toBeFalse();
});

it('renders a no-write beta preview with real project content and demonstration result data', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    VotingWindow::query()->create([
        'event_key' => 'talenton-2026-beta',
        'opens_at' => CarbonImmutable::parse('2026-08-13 15:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 16:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    Project::factory()->count(4)->sequence(
        fn ($sequence): array => [
            'slug' => 'beta-preview-project-'.($sequence->index + 1),
            'display_order' => $sequence->index + 1,
            'project_name' => 'Proyecto beta '.($sequence->index + 1),
            'is_published' => true,
        ],
    )->create();

    $before = [
        PopularVoteResult::query()->count(),
        PopularVoteResultEntry::query()->count(),
        FinalEventResult::query()->count(),
    ];

    $this->actingAs($admin)
        ->get('/beta')
        ->assertOk()
        ->assertDontSee('PREVISUALIZACIÓN BETA')
        ->assertDontSee('Resultado del voto popular');

    $this->actingAs($admin)
        ->get('/beta?preview_results=1')
        ->assertOk()
        ->assertSee('PREVISUALIZACIÓN BETA · DATOS DE DEMOSTRACIÓN')
        ->assertSee('Resultado del voto popular')
        ->assertSee('30,00 puntos sobre 30')
        ->assertSee('Ganador del viaje a China')
        ->assertSee('/beta/proyectos/beta-preview-project-1', false);

    expect([
        PopularVoteResult::query()->count(),
        PopularVoteResultEntry::query()->count(),
        FinalEventResult::query()->count(),
    ])->toBe($before);
});

it('uses the route-bound beta window for the protected vote screen', function () {
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $admin = User::factory()->create(['is_admin' => true]);
    VotingWindow::query()->create([
        'event_key' => 'talenton-2026-beta',
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    Project::factory()->create(['is_published' => true]);

    $this->actingAs($admin)
        ->get('/beta/votar')
        ->assertOk()
        ->assertSee('Elige una candidatura')
        ->assertSee('ENTORNO BETA · LOS VOTOS NO TIENEN VALIDEZ');
});

it('keeps beta project navigation inside the protected beta voting route', function () {
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $admin = User::factory()->create(['is_admin' => true]);
    VotingWindow::query()->create([
        'event_key' => 'talenton-2026-beta',
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    $project = Project::factory()->create(['is_published' => true]);

    $this->actingAs($admin)
        ->get('/beta/proyectos/'.$project->slug)
        ->assertOk()
        ->assertSee('/beta/votar?proyecto='.$project->slug, false)
        ->assertSee('ENTORNO BETA · LOS VOTOS NO TIENEN VALIDEZ');
});

it('binds beta screens to the beta window without exposing a browser-selectable event key', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    VotingWindow::query()->create([
        'event_key' => 'talenton-2026-beta',
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);

    $this->actingAs($admin)
        ->get('/beta?event_key=talenton-2026')
        ->assertOk()
        ->assertSee('ENTORNO BETA · LOS VOTOS NO TIENEN VALIDEZ')
        ->assertDontSee('Reservar plaza')
        ->assertHeader('X-Robots-Tag', 'noindex, noarchive, nofollow')
        ->assertHeaderContains('Cache-Control', 'no-store');
});

function betaContextVote(VotingWindow $window, Project $project, string $identity): Vote
{
    $identityHash = hash('sha256', $identity);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $identityHash,
        'expires_at' => CarbonImmutable::parse('2026-08-13 19:00:00 UTC'),
        'verified_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'used_at' => CarbonImmutable::parse('2026-08-13 17:01:00 UTC'),
        'last_sent_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'active_slot' => null,
    ]);

    return Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => $identityHash,
        'verification_id' => $verification->id,
    ]);
}
