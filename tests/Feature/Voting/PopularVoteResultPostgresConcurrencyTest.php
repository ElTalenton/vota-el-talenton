<?php

use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\User;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Results\CalculatePopularVoteResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (getenv('VOTING_TEST_PG_DATABASE') === false) {
    return;
}

beforeEach(function () {
    if (! extension_loaded('pdo_pgsql') || ! function_exists('proc_open')) {
        test()->fail('The persisted-results PostgreSQL harness requires pdo_pgsql and process support.');
    }

    $database = (string) getenv('VOTING_TEST_PG_DATABASE');

    if (! str_starts_with($database, 'el_talenton_task6_')) {
        test()->fail('VOTING_TEST_PG_DATABASE must be the PostgreSQL Gate disposable database.');
    }

    $base = Config::get('database.connections.pgsql');
    Config::set('database.connections.popular_results_pg_a', [...$base, 'database' => $database, 'application_name' => 'talenton-results-parent-a']);
    Config::set('database.connections.popular_results_pg_b', [...$base, 'database' => $database, 'application_name' => 'talenton-results-parent-b']);
    DB::purge('popular_results_pg_a');
    DB::purge('popular_results_pg_b');
    DB::setDefaultConnection('popular_results_pg_a');
    Artisan::call('migrate', ['--database' => 'popular_results_pg_a', '--force' => true]);
    popularResultResetPostgresTables($database);
    CarbonImmutable::setTestNow('2026-08-31 18:00:00 UTC');
});

afterEach(function () {
    DB::disconnect('popular_results_pg_a');
    DB::disconnect('popular_results_pg_b');
    DB::setDefaultConnection('sqlite');
    CarbonImmutable::setTestNow();
});

it('returns one persisted snapshot to two simultaneous closed-window calculations', function () {
    $window = popularResultPgWindow();
    $actor = User::query()->create([
        'name' => 'Results Admin',
        'email' => 'results-admin@example.test',
        'password' => 'password',
        'is_admin' => true,
    ]);
    $project = popularResultPgProject();
    popularResultPgVote($window, $project);

    $workers = [
        popularResultStartWorker($window->id, $actor->id),
        popularResultStartWorker($window->id, $actor->id),
    ];

    foreach ($workers as $worker) {
        fwrite($worker['pipes'][0], "GO\n");
        fclose($worker['pipes'][0]);
    }

    $results = array_map(popularResultFinishWorker(...), $workers);

    expect(array_unique($results))->toHaveCount(1)
        ->and(PopularVoteResult::on('popular_results_pg_a')->count())->toBe(1);
});

it('enforces state and snapshot immutability through PostgreSQL query-builder writes', function () {
    $window = popularResultPgWindow();
    $actor = User::query()->create([
        'name' => 'Results Admin',
        'email' => 'results-invariants@example.test',
        'password' => 'password',
        'is_admin' => true,
    ]);
    $project = popularResultPgProject();

    expect(fn () => DB::table('popular_vote_results')->insert([
        'voting_window_id' => $window->id,
        'status' => 'tied',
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
    ]))->toThrow(QueryException::class);

    popularResultPgVote($window, $project);
    $result = app(CalculatePopularVoteResult::class)->execute($window, $actor);
    $entry = $result->entries->sole();

    expect(fn () => DB::table('popular_vote_results')
        ->where('id', $result->id)
        ->update(['total_valid_votes' => 2]))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('popular_vote_result_entries')->where('id', $entry->id)->delete())
        ->toThrow(QueryException::class);
});

function popularResultResetPostgresTables(string $expectedDatabase): void
{
    $connection = DB::connection('popular_results_pg_a');

    expect($connection->scalar('select current_database()'))->toBe($expectedDatabase);

    $connection->unprepared(<<<'SQL'
        TRUNCATE TABLE
            popular_vote_result_entries,
            popular_vote_results,
            security_events,
            votes,
            vote_verifications,
            voting_windows,
            project_members,
            projects,
            passkeys,
            password_reset_tokens,
            sessions,
            cache_locks,
            cache,
            failed_jobs,
            job_batches,
            jobs,
            users
        RESTART IDENTITY CASCADE
        SQL);
}

function popularResultPgWindow(): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => 'popular-results-pg-window',
        'opens_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-31 17:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function popularResultPgProject(): Project
{
    return Project::factory()->create([
        'slug' => 'popular-results-pg-project',
        'display_order' => 1,
    ]);
}

function popularResultPgVote(VotingWindow $window, Project $project): Vote
{
    $hash = hash('sha256', 'popular-results-pg-voter');
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $hash,
        'expires_at' => CarbonImmutable::parse('2026-08-31 20:00:00 UTC'),
        'verified_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'used_at' => CarbonImmutable::parse('2026-08-31 16:30:00 UTC'),
        'last_sent_at' => CarbonImmutable::parse('2026-08-31 16:00:00 UTC'),
        'active_slot' => null,
    ]);

    return Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => $hash,
        'verification_id' => $verification->id,
    ]);
}

/** @return array{process: resource, pipes: array<int, resource>} */
function popularResultStartWorker(int $windowId, int $actorId): array
{
    $descriptor = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $base = Config::get('database.connections.pgsql');
    $environment = array_merge(getenv(), [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => (string) ($base['host'] ?? '127.0.0.1'),
        'DB_PORT' => (string) ($base['port'] ?? '5432'),
        'DB_DATABASE' => (string) getenv('VOTING_TEST_PG_DATABASE'),
        'DB_USERNAME' => (string) ($base['username'] ?? ''),
    ]);
    $process = proc_open(
        [PHP_BINARY, base_path('tests/Support/popular_vote_result_pg_worker.php'), (string) $windowId, (string) $actorId],
        $descriptor,
        $pipes,
        base_path(),
        $environment,
    );

    if (! is_resource($process) || trim((string) fgets($pipes[1])) !== 'READY') {
        throw new RuntimeException('Persisted-result PostgreSQL worker readiness failed.');
    }

    return compact('process', 'pipes');
}

/** @param array{process: resource, pipes: array<int, resource>} $worker */
function popularResultFinishWorker(array $worker): int
{
    $line = trim((string) fgets($worker['pipes'][1]));
    $stderr = trim((string) stream_get_contents($worker['pipes'][2]));
    fclose($worker['pipes'][1]);
    fclose($worker['pipes'][2]);
    $exit = proc_close($worker['process']);

    if ($exit !== 0 || ! preg_match('/^RESULT:(\d+)$/', $line, $matches)) {
        throw new RuntimeException('Persisted-result PostgreSQL worker failed: '.$line.' '.$stderr);
    }

    return (int) $matches[1];
}
