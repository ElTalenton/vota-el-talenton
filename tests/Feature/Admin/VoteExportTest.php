<?php

use App\Enums\SecurityEventType;
use App\Http\Controllers\Admin\VoteExportController;
use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use Database\Seeders\ProjectSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['voting.window.event_key' => 'talenton-2026']);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $this->seed(ProjectSeeder::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('exposes only an authenticated authorized POST export and repeats authorization in the controller', function () {
    taskFiveExportWindow();
    $nonAdmin = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);

    $this->post('/admin/votos/exportar')->assertRedirect('/login');
    $this->actingAs($nonAdmin)->post('/admin/votos/exportar')->assertForbidden();
    $this->actingAs($admin)->get('/admin/votos/exportar')->assertMethodNotAllowed();

    $this->actingAs($nonAdmin);
    expect(fn () => app(VoteExportController::class)())
        ->toThrow(AuthorizationException::class);
});

it('streams a fresh aggregate-only CSV with exact headers percentages and private cache controls', function () {
    $window = taskFiveExportWindow();
    $projects = Project::query()->orderBy('display_order')->take(2)->get();
    taskFiveExportVote($window, $projects[0], 'csv-one');
    taskFiveExportVote($window, $projects[0], 'csv-two');
    taskFiveExportVote($window, $projects[1], 'csv-three');
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)->post('/admin/votos/exportar')->assertOk();
    $content = $response->streamedContent();
    $records = taskFiveParseCsv($content);

    $response
        ->assertDownload('el-talenton-2026-votos-20260813T180000Z.csv')
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    expect($response->headers->get('Pragma'))->toBe('no-cache')
        ->and($records)->toHaveCount(10)
        ->and($records[0])->toBe(['Candidatura', 'Recuento', 'Porcentaje', 'Total', 'Exportado en UTC'])
        ->and($records[1][0])->toBe($projects[0]->project_name)
        ->and($records[1][1])->toBe('2')
        ->and($records[1][2])->toBe('66.7')
        ->and($records[1][3])->toBe('3')
        ->and($records[1][4])->toBe('2026-08-13T18:00:00+00:00')
        ->and($records[2][2])->toBe('33.3')
        ->and(array_column(array_slice($records, 1), 3))->each->toBe('3');

    $event = SecurityEvent::query()->sole();
    expect($event->event_type)->toBe(SecurityEventType::VoteExported)
        ->and($event->voting_window_id)->toBe($window->id)
        ->and($event->actor_user_id)->toBe($admin->id)
        ->and($event->verification_public_id)->toBeNull()
        ->and($event->email_hash)->toBeNull()
        ->and($event->ip_hash)->toBeNull()
        ->and($event->metadata)->toBeNull();
});

it('neutralizes spreadsheet formulas and control newlines while preserving one physical row per candidature', function () {
    $window = taskFiveExportWindow();
    $dangerous = [
        "  =SUM(1,1)\r\nInjected",
        '+cmd|payload',
        '-1+2',
        "\t@danger",
        'Safe, "quoted" project',
    ];
    $projects = Project::query()->orderBy('display_order')->take(count($dangerous))->get();

    foreach ($projects as $index => $project) {
        $project->update(['project_name' => $dangerous[$index]]);
    }
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)->post('/admin/votos/exportar')->assertOk();
    $content = $response->streamedContent();
    $records = taskFiveParseCsv($content);
    $names = array_column(array_slice($records, 1), 0);

    expect($records)->toHaveCount(10)
        ->and($names[0])->toStartWith("'")->not->toContain("\r")->not->toContain("\n")
        ->and($names[1])->toStartWith("'+")
        ->and($names[2])->toStartWith("'-")
        ->and($names[3])->toStartWith("'")->not->toContain("\t")
        ->and($names[4])->toBe('Safe, "quoted" project')
        ->and(substr_count($content, "\n"))->toBe(10);
});

it('never exports voter or security identifiers or operational event detail', function () {
    $window = taskFiveExportWindow();
    $project = Project::query()->orderBy('display_order')->firstOrFail();
    $identity = str_repeat('e', 64);
    $ipHash = str_repeat('f', 64);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => '01923456-7890-7000-8000-000000000088',
        'email_hash' => $identity,
        'email_encrypted' => 'csv-private@example.test',
        'ip_hash' => $ipHash,
        'expires_at' => '2026-08-13 19:00:00 UTC',
        'verified_at' => '2026-08-13 17:00:00 UTC',
        'used_at' => '2026-08-13 17:59:00 UTC',
        'last_sent_at' => '2026-08-13 17:00:00 UTC',
        'active_slot' => null,
    ]);
    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => $identity,
        'verification_id' => $verification->id,
    ]);
    SecurityEvent::query()->create([
        'voting_window_id' => $window->id,
        'event_type' => SecurityEventType::RateLimited,
        'verification_public_id' => $verification->public_id,
        'email_hash' => $identity,
        'ip_hash' => $ipHash,
        'metadata' => ['reason' => 'verify'],
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $content = $this->actingAs($admin)->post('/admin/votos/exportar')->streamedContent();

    expect($content)
        ->not->toContain('csv-private@example.test')
        ->not->toContain($identity)
        ->not->toContain($ipHash)
        ->not->toContain('01923456-7890-7000-8000-000000000088')
        ->not->toContain('verification')
        ->not->toContain('session')
        ->not->toContain('rate_limited');
});

it('fails closed instead of returning an unaudited export', function () {
    taskFiveExportWindow();
    $admin = User::factory()->create(['is_admin' => true]);
    DB::unprepared(<<<'SQL'
        CREATE TRIGGER task_five_fail_export_audit
        BEFORE INSERT ON security_events
        WHEN NEW.event_type = 'vote_exported'
        BEGIN
            SELECT RAISE(ABORT, 'task five forced export audit failure');
        END
        SQL);
    $this->actingAs($admin)->withoutExceptionHandling();

    expect(fn () => $this->post('/admin/votos/exportar'))
        ->toThrow(QueryException::class)
        ->and(SecurityEvent::query()->count())->toBe(0);
});

function taskFiveExportWindow(): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => 'talenton-2026',
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 20:00:00 UTC',
        'timezone' => 'Atlantic/Canary',
    ]);
}

function taskFiveExportVote(VotingWindow $window, Project $project, string $identity): Vote
{
    $identityHash = hash('sha256', $identity);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $identityHash,
        'expires_at' => '2026-08-13 19:00:00 UTC',
        'verified_at' => '2026-08-13 17:00:00 UTC',
        'used_at' => '2026-08-13 17:59:00 UTC',
        'last_sent_at' => '2026-08-13 17:00:00 UTC',
        'active_slot' => null,
    ]);

    return Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => $identityHash,
        'verification_id' => $verification->id,
    ]);
}

/** @return list<list<string>> */
function taskFiveParseCsv(string $content): array
{
    $lines = array_values(array_filter(explode("\n", $content), fn (string $line): bool => $line !== ''));

    return array_map(
        fn (string $line): array => str_getcsv($line, ',', '"', ''),
        $lines,
    );
}
