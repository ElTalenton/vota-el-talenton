<?php

use App\Enums\SecurityEventType;
use App\Livewire\Admin\Dashboard;
use App\Models\FinalEventResult;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Admin\VotingMetricsRepository;
use Carbon\CarbonImmutable;
use Database\Seeders\ProjectSeeder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

function taskFiveDashboardDocument(TestResponse|string $response): DOMDocument
{
    $html = $response instanceof TestResponse ? $response->getContent() : $response;
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return $document;
}

beforeEach(function () {
    config(['voting.window.event_key' => 'talenton-2026']);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $this->seed(ProjectSeeder::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('keeps dashboard responses private and repeats authorization at the Livewire action boundary', function () {
    taskFiveDashboardWindow();
    $nonAdmin = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);

    $this->get('/admin')->assertRedirect('/login');
    $this->actingAs($nonAdmin)->get('/admin')->assertForbidden();

    $response = $this->actingAs($admin)->get('/admin')->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    $response->assertSee('noindex, nofollow', false);

    Livewire::actingAs($nonAdmin);
    Livewire::test(Dashboard::class)->assertForbidden();

    Livewire::actingAs($admin);
    $component = Livewire::test(Dashboard::class)->assertOk();
    Livewire::actingAs($nonAdmin);
    $component->call('refresh')->assertForbidden();
});

it('keeps calculated-result and final-winner controls private and reauthorizes each mutation', function () {
    $window = taskFiveDashboardWindow([
        'opens_at' => '2026-08-13 16:00:00 UTC',
        'closes_at' => '2026-08-13 17:00:00 UTC',
    ]);
    $winner = Project::query()->orderBy('display_order')->firstOrFail();
    taskFiveDashboardVote($window, $winner, 'private-result-control', '2026-08-13 16:55:00 UTC');
    $admin = User::factory()->create(['is_admin' => true]);
    $nonAdmin = User::factory()->create();

    Livewire::actingAs($admin);
    $component = Livewire::test(Dashboard::class)
        ->call('calculatePopularResult')
        ->assertSee('Resultado popular calculado')
        ->set('finalWinnerProjectId', $winner->id)
        ->call('publishFinalWinner')
        ->assertSee('Ganador del viaje a China publicado');

    expect(PopularVoteResult::query()->where('voting_window_id', $window->id)->exists())->toBeTrue()
        ->and(FinalEventResult::query()->where('event_key', $window->event_key)->exists())->toBeTrue();

    Livewire::actingAs($nonAdmin);
    $component->call('unpublishPopularResult')->assertForbidden();
});

it('fails safely without offering final-winner publication before its additive table is available', function () {
    taskFiveDashboardWindow();
    Schema::drop('final_event_results');
    $admin = User::factory()->create(['is_admin' => true]);

    Livewire::actingAs($admin);
    Livewire::test(Dashboard::class)
        ->assertSee('La capa del ganador del viaje a China aún no está disponible.')
        ->assertDontSee('Publicar ganador del viaje a China')
        ->call('publishFinalWinner')
        ->assertSee('La capa del ganador del viaje a China aún no está disponible.')
        ->call('unpublishFinalWinner')
        ->assertSee('La capa del ganador del viaje a China aún no está disponible.');
});

it('rejects all popular-result actions before the additive result tables are available', function () {
    taskFiveDashboardWindow();
    Schema::drop('popular_vote_results');
    $admin = User::factory()->create(['is_admin' => true]);

    Livewire::actingAs($admin);
    Livewire::test(Dashboard::class)
        ->assertSee('La capa de resultados aún no está disponible.')
        ->call('calculatePopularResult')
        ->assertSet('resultError', 'La capa de resultados aún no está disponible.')
        ->call('publishPopularResult')
        ->assertSet('resultError', 'La capa de resultados aún no está disponible.')
        ->call('unpublishPopularResult')
        ->assertSet('resultError', 'La capa de resultados aún no está disponible.');
});

it('renders the empty real snapshot with stable total and accessible text-first in-cell bars', function () {
    taskFiveDashboardWindow();
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)->get('/admin')->assertOk();
    $xpath = new DOMXPath(taskFiveDashboardDocument($response));

    $response->assertSeeInOrder([
        'Administración de votación',
        'Estado de la votación',
        'Abierta',
        'Votos válidos',
        '0',
        'Votos válidos por candidatura',
        'Todavía no hay votos válidos',
        'Señales operativas · últimas 24 h',
        'Configuración de la ventana',
    ]);

    expect($xpath->query('//*[@data-dashboard-total]')->length)->toBe(1)
        ->and(trim($xpath->evaluate('string(//*[@data-dashboard-total]//*[@data-total-value])')))->toBe('0')
        ->and(trim($xpath->evaluate('string(//*[@data-opens-at-value])')))->not->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-closes-at-value])')))->not->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-last-vote-value])')))->toBe('Sin votos todavía')
        ->and(trim($xpath->evaluate('string(//*[@data-verification-requests-value])')))->toBe('0')
        ->and(trim($xpath->evaluate('string(//*[@data-verification-failures-value])')))->toBe('0')
        ->and(trim($xpath->evaluate('string(//*[@data-rate-limited-events-value])')))->toBe('0')
        ->and($xpath->query('//*[@data-admin-dashboard]//table')->length)->toBe(1)
        ->and($xpath->query('//*[@data-admin-dashboard]//table/caption')->length)->toBe(1)
        ->and($xpath->query('//*[@data-admin-dashboard]//table/thead//th[@scope="col"]')->length)->toBe(4)
        ->and($xpath->query('//*[@data-admin-dashboard]//table/tbody/tr')->length)->toBe(9)
        ->and($xpath->query('//*[@data-admin-dashboard]//*[@data-percentage-text and contains(normalize-space(), "0,0 %")]')->length)->toBe(9)
        ->and($xpath->query('//*[@data-admin-dashboard]//*[@data-percentage-bar and @aria-hidden="true"]')->length)->toBe(9)
        ->and($xpath->query('//*[@data-admin-dashboard]//*[self::canvas or self::svg]')->length)->toBe(0)
        ->and($xpath->query('//*[@data-admin-dashboard]//*[@data-project-table-scroll and @tabindex="0" and @aria-describedby="table-scroll-hint"]')->length)->toBe(1);

    $response
        ->assertSee('wire:poll.visible.15s="refresh"', false)
        ->assertSee('wire:click="refreshManually"', false)
        ->assertSee('wire:loading.attr="disabled"', false)
        ->assertDontSee('Datos de prueba · Sprint 1');
});

it('restores the refresh control after a manual update without making polling steal focus', function () {
    taskFiveDashboardWindow();
    $admin = User::factory()->create(['is_admin' => true]);

    Livewire::actingAs($admin);
    $component = Livewire::test(Dashboard::class)
        ->call('refresh')
        ->assertNotDispatched('dashboard-manual-refresh-complete')
        ->call('refreshManually')
        ->assertDispatched('dashboard-manual-refresh-complete');
    $xpath = new DOMXPath(taskFiveDashboardDocument($component->html()));
    $root = $xpath->query('//*[@data-admin-dashboard]')->item(0);
    $button = $xpath->query('//*[@data-dashboard-refresh]')->item(0);

    expect($root)->toBeInstanceOf(DOMElement::class)
        ->and($root->getAttribute('wire:poll.visible.15s'))->toBe('refresh')
        ->and($root->getAttribute('x-on:dashboard-manual-refresh-complete.window'))->toContain('[data-dashboard-refresh]')
        ->and($root->getAttribute('x-on:dashboard-manual-refresh-complete.window'))->toContain('.focus()')
        ->and($button)->toBeInstanceOf(DOMElement::class)
        ->and($button->getAttribute('wire:click'))->toBe('refreshManually')
        ->and($button->getAttribute('wire:target'))->toBe('refreshManually');
});

it('renders real counts percentages Canary times operational signals and the closed state', function () {
    $window = taskFiveDashboardWindow([
        'opens_at' => '2026-08-13 16:00:00 UTC',
        'closes_at' => '2026-08-13 18:00:00 UTC',
    ]);
    $projects = Project::query()->orderBy('display_order')->take(2)->get();
    taskFiveDashboardVote($window, $projects[0], 'one', '2026-08-13 17:50:00 UTC');
    taskFiveDashboardVote($window, $projects[0], 'two', '2026-08-13 17:55:00 UTC');
    taskFiveDashboardVote($window, $projects[1], 'three', '2026-08-13 17:59:00 UTC');
    taskFiveDashboardEvent($window, SecurityEventType::VerificationRequested, '2026-08-13 17:30:00 UTC');
    taskFiveDashboardEvent($window, SecurityEventType::VerificationFailed, '2026-08-13 17:31:00 UTC');
    taskFiveDashboardEvent($window, SecurityEventType::RateLimited, '2026-08-13 17:32:00 UTC');
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)->get('/admin')->assertOk();
    $xpath = new DOMXPath(taskFiveDashboardDocument($response));

    $response
        ->assertSee('Cerrada')
        ->assertSee('66,7 %')
        ->assertSee('33,3 %')
        ->assertSee('Último voto')
        ->assertSee('Hora de Canarias')
        ->assertSee('Solicitudes de código')
        ->assertSee('Verificaciones fallidas')
        ->assertSee('Eventos limitados')
        ->assertSee('Intentos marcados')
        ->assertSee('No disponible');

    expect(trim($xpath->evaluate('string(//*[@data-dashboard-total]//*[@data-total-value])')))->toBe('3')
        ->and($xpath->query('//*[@data-admin-dashboard]//*[@data-window-state="closed"]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-admin-dashboard]//time[@datetime="2026-08-13T17:59:00+00:00"]')->length)->toBeGreaterThanOrEqual(1);
});

it('shows an unavailable total rather than fabricating zero on the initial repository failure', function () {
    taskFiveDashboardWindow();
    $admin = User::factory()->create(['is_admin' => true]);
    $repository = Mockery::mock(VotingMetricsRepository::class);
    $repository->shouldReceive('snapshot')->andThrow(new RuntimeException('sentinel internal detail'));
    app()->instance(VotingMetricsRepository::class, $repository);

    Livewire::actingAs($admin);
    $component = Livewire::test(Dashboard::class)
        ->assertSet('validVotes', null)
        ->assertSet('dataState', 'unavailable')
        ->assertSet('freshness', 'unavailable')
        ->assertSet('windowStatus', 'temporary_error')
        ->assertSee('Error temporal')
        ->assertSee('No se han podido cargar los datos privados')
        ->assertSee('—')
        ->assertDontSee('sentinel internal detail');

    $xpath = new DOMXPath(taskFiveDashboardDocument($component->html()));
    expect(trim($xpath->evaluate('string(//*[@data-dashboard-total]//*[@data-total-value])')))->toBe('—')
        ->and($xpath->query('//*[@data-admin-dashboard]//table/tbody/tr')->length)->toBe(0)
        ->and(trim($xpath->evaluate('string(//*[@data-opens-at-value])')))->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-closes-at-value])')))->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-last-vote-value])')))->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-last-updated-value])')))->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-verification-requests-value])')))->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-verification-failures-value])')))->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-rate-limited-events-value])')))->toBe('No disponible')
        ->and(trim($xpath->evaluate('string(//*[@data-flagged-events-value])')))->toBe('No disponible');
});

it('preserves the complete last good snapshot as stale after refresh failure and clears it on recovery', function () {
    $window = taskFiveDashboardWindow();
    $project = Project::query()->orderBy('display_order')->firstOrFail();
    taskFiveDashboardVote($window, $project, 'stable-vote', '2026-08-13 17:59:00 UTC');
    $real = app(VotingMetricsRepository::class);
    $first = $real->snapshot(CarbonImmutable::parse('2026-08-13 18:00:00 UTC'));

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $second = $real->snapshot(CarbonImmutable::parse('2026-08-13 18:01:00 UTC'));
    $repository = Mockery::mock(VotingMetricsRepository::class);
    $repository->shouldReceive('snapshot')->once()->andReturn($first);
    $repository->shouldReceive('snapshot')->once()->andThrow(new RuntimeException('private database detail'));
    $repository->shouldReceive('snapshot')->once()->andReturn($second);
    app()->instance(VotingMetricsRepository::class, $repository);
    $admin = User::factory()->create(['is_admin' => true]);

    Livewire::actingAs($admin);
    $component = Livewire::test(Dashboard::class)
        ->assertSet('validVotes', 1)
        ->assertSet('lastUpdatedAt', '2026-08-13T18:00:00+00:00')
        ->call('refresh')
        ->assertSet('validVotes', 1)
        ->assertSet('freshness', 'stale')
        ->assertSet('lastUpdatedAt', '2026-08-13T18:00:00+00:00')
        ->assertSee('Datos desactualizados')
        ->assertDontSee('private database detail')
        ->call('refresh')
        ->assertSet('freshness', 'fresh')
        ->assertSet('lastUpdatedAt', '2026-08-13T18:01:00+00:00')
        ->assertDontSee('Datos desactualizados');

    expect($component->get('projectRows'))->toHaveCount(9);
});

it('keeps voter and security identifiers out of the dashboard html and Livewire snapshot', function () {
    $window = taskFiveDashboardWindow();
    $project = Project::query()->orderBy('display_order')->firstOrFail();
    $identity = str_repeat('e', 64);
    $ipHash = str_repeat('f', 64);
    taskFiveDashboardVote($window, $project, $identity, '2026-08-13 17:59:00 UTC', true);
    SecurityEvent::query()->create([
        'voting_window_id' => $window->id,
        'event_type' => SecurityEventType::VerificationFailed,
        'verification_public_id' => '01923456-7890-7000-8000-000000000099',
        'email_hash' => $identity,
        'ip_hash' => $ipHash,
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    Livewire::actingAs($admin);
    $component = Livewire::test(Dashboard::class);
    $serialized = $component->html().json_encode($component->snapshot, JSON_THROW_ON_ERROR);

    expect($serialized)
        ->not->toContain($identity)
        ->not->toContain($ipHash)
        ->not->toContain('01923456-7890-7000-8000-000000000099')
        ->not->toContain('private-voter@example.test');
});

it('does not expose aggregate results or export endpoints through public result routes', function () {
    taskFiveDashboardWindow();

    foreach (['/', '/proyectos/gran-canaria-ruta-sonora', '/votar'] as $publicPath) {
        $this->get($publicPath)
            ->assertOk()
            ->assertDontSee('Votos válidos por candidatura')
            ->assertDontSee('/admin/votos/exportar');
    }

    foreach (['/resultados', '/resultados/parciales', '/api/resultados'] as $resultsPath) {
        $this->get($resultsPath)->assertNotFound();
    }
});

/** @param array<string, string|null> $attributes */
function taskFiveDashboardWindow(array $attributes = []): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => 'talenton-2026',
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 20:00:00 UTC',
        'timezone' => 'Atlantic/Canary',
        ...$attributes,
    ]);
}

function taskFiveDashboardVote(
    VotingWindow $window,
    Project $project,
    string $identity,
    string $createdAt,
    bool $identityIsLiteral = false,
): Vote {
    $identityHash = $identityIsLiteral ? $identity : hash('sha256', $identity);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $identityHash,
        'email_encrypted' => $identityIsLiteral ? 'private-voter@example.test' : null,
        'expires_at' => '2026-08-13 19:00:00 UTC',
        'verified_at' => '2026-08-13 17:00:00 UTC',
        'used_at' => $createdAt,
        'last_sent_at' => '2026-08-13 17:00:00 UTC',
        'active_slot' => null,
    ]);
    $vote = Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => $identityHash,
        'verification_id' => $verification->id,
    ]);
    $vote->forceFill(['created_at' => CarbonImmutable::parse($createdAt)])->save();

    return $vote->fresh();
}

function taskFiveDashboardEvent(
    VotingWindow $window,
    SecurityEventType $type,
    string $createdAt,
): SecurityEvent {
    $event = SecurityEvent::query()->create([
        'voting_window_id' => $window->id,
        'event_type' => $type,
    ]);
    $event->forceFill(['created_at' => CarbonImmutable::parse($createdAt)])->save();

    return $event->fresh();
}
