<?php

use App\Models\Project;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Casting\CastVoteStatus;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (getenv('VOTING_TEST_PG_DATABASE') === false) {
    return;
}

beforeEach(function () {
    if (! extension_loaded('pdo_pgsql') || ! function_exists('proc_open')) {
        test()->fail('The explicit Task 4 PostgreSQL harness requires pdo_pgsql and process support.');
    }

    $database = (string) getenv('VOTING_TEST_PG_DATABASE');

    if (! str_starts_with($database, 'el_talenton_task4_') && ! str_starts_with($database, 'el_talenton_task6_')) {
        test()->fail('VOTING_TEST_PG_DATABASE must be a Task 4 or Gate 2 disposable database.');
    }

    $base = Config::get('database.connections.pgsql');
    Config::set('database.connections.task4_pg_a', [...$base, 'database' => $database, 'application_name' => 'talenton-task4-parent-a']);
    Config::set('database.connections.task4_pg_b', [...$base, 'database' => $database, 'application_name' => 'talenton-task4-parent-b']);
    DB::purge('task4_pg_a');
    DB::purge('task4_pg_b');
    DB::setDefaultConnection('task4_pg_a');
    Artisan::call('migrate', ['--database' => 'task4_pg_a', '--force' => true]);
    taskFourResetPostgresTables($database);
    DB::setDefaultConnection('task4_pg_a');
});

afterEach(function () {
    DB::disconnect('task4_pg_a');
    DB::disconnect('task4_pg_b');
    DB::setDefaultConnection('sqlite');
});

function taskFourResetPostgresTables(string $expectedDatabase): void
{
    $connection = DB::connection('task4_pg_a');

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

it('linearizes two simultaneous confirmations of the same verification', function () {
    $window = taskFourPgWindow('task4-pg-same-verification');
    $project = taskFourPgProject('task4-pg-same-project');
    [$verification, $flow] = taskFourPgVerification($window, str_repeat('1', 64));

    $results = taskFourRunParallelCasts([
        [$window->id, $project->slug, $verification->public_id, $flow],
        [$window->id, $project->slug, $verification->public_id, $flow],
    ]);

    sort($results);

    expect($results)->toBe([
        CastVoteStatus::AlreadyRecorded->value,
        CastVoteStatus::Recorded->value,
    ])->and(Vote::on('task4_pg_a')->count())->toBe(1);
});

it('translates a simultaneous duplicate identity race after PostgreSQL rollback', function () {
    $window = taskFourPgWindow('task4-pg-duplicate-identity');
    $project = taskFourPgProject('task4-pg-duplicate-project');
    [$first, $firstFlow] = taskFourPgVerification($window, str_repeat('2', 64), ['active_slot' => null]);
    [$second, $secondFlow] = taskFourPgVerification($window, str_repeat('2', 64), ['active_slot' => null]);

    $results = taskFourRunParallelCasts([
        [$window->id, $project->slug, $first->public_id, $firstFlow],
        [$window->id, $project->slug, $second->public_id, $secondFlow],
    ]);
    sort($results);

    expect($results)->toBe([
        CastVoteStatus::AlreadyVoted->value,
        CastVoteStatus::Recorded->value,
    ])->and(Vote::on('task4_pg_a')->count())->toBe(1);
});

it('rejects a cast that overlaps a committed window close', function () {
    $window = taskFourPgWindow('task4-pg-closing');
    $project = taskFourPgProject('task4-pg-closing-project');
    [$verification, $flow] = taskFourPgVerification($window, str_repeat('3', 64));
    $parent = DB::connection('task4_pg_a');
    $parent->beginTransaction();
    $parent->selectOne('select id from voting_windows where id = ? for update', [$window->id]);
    $parent->update('update voting_windows set closes_at = ? where id = ?', [now('UTC'), $window->id]);

    try {
        $result = taskFourRunBlockedCast(
            [$window->id, $project->slug, $verification->public_id, $flow],
            (int) $parent->selectOne('select pg_backend_pid() as pid')->pid,
            fn () => $parent->commit(),
        );
    } finally {
        if ($parent->transactionLevel() > 0) {
            $parent->rollBack();
        }
    }

    expect($result)->toBe(CastVoteStatus::WindowUnavailable->value)
        ->and(Vote::on('task4_pg_a')->count())->toBe(0);
});

it('rejects a cast that overlaps a committed candidature unpublish', function () {
    $window = taskFourPgWindow('task4-pg-unpublishing');
    $project = taskFourPgProject('task4-pg-unpublishing-project');
    [$verification, $flow] = taskFourPgVerification($window, str_repeat('4', 64));
    $parent = DB::connection('task4_pg_a');
    $parent->beginTransaction();
    $parent->selectOne('select id from voting_windows where id = ? for update', [$window->id]);
    $parent->selectOne('select id from projects where id = ? for update', [$project->id]);
    $parent->update('update projects set is_published = false where id = ?', [$project->id]);

    try {
        $result = taskFourRunBlockedCast(
            [$window->id, $project->slug, $verification->public_id, $flow],
            (int) $parent->selectOne('select pg_backend_pid() as pid')->pid,
            fn () => $parent->commit(),
        );
    } finally {
        if ($parent->transactionLevel() > 0) {
            $parent->rollBack();
        }
    }

    expect($result)->toBe(CastVoteStatus::ProjectUnavailable->value)
        ->and(Vote::on('task4_pg_a')->count())->toBe(0);
});

/** @param list<array{int, string, string, string}> $casts @return list<string> */
function taskFourRunParallelCasts(array $casts): array
{
    $workers = array_map(taskFourStartCastWorker(...), $casts);
    $backendPids = array_column($workers, 'backend_pid');

    expect(array_values(array_unique($backendPids)))->toHaveCount(count($workers));

    foreach ($workers as $worker) {
        fwrite($worker['pipes'][0], $worker['input']."\n");
        fwrite($worker['pipes'][0], "GO\n");
        fclose($worker['pipes'][0]);
    }

    return array_map(taskFourFinishCastWorker(...), $workers);
}

/** @param array{int, string, string, string} $cast */
function taskFourRunBlockedCast(array $cast, int $expectedBlockerPid, Closure $releaseLock): string
{
    $worker = taskFourStartCastWorker($cast);
    fwrite($worker['pipes'][0], $worker['input']."\n");
    fwrite($worker['pipes'][0], "GO\n");
    fclose($worker['pipes'][0]);
    $backendPid = $worker['backend_pid'];
    $observedLockWait = false;
    $deadline = microtime(true) + 3;

    while (microtime(true) < $deadline) {
        $activity = DB::connection('task4_pg_b')->selectOne(
            'select wait_event_type, pg_blocking_pids(?)::text as blocking_pids from pg_stat_activity where pid = ?',
            [$backendPid, $backendPid],
        );

        $blockingPids = array_filter(explode(',', trim((string) ($activity->blocking_pids ?? ''), '{}')));

        if (($activity->wait_event_type ?? null) === 'Lock' && in_array((string) $expectedBlockerPid, $blockingPids, true)) {
            $observedLockWait = true;
            break;
        }

        usleep(10_000);
    }

    if (! $observedLockWait) {
        proc_terminate($worker['process']);
        proc_close($worker['process']);
        throw new RuntimeException('The cast did not overlap the PostgreSQL admin lock.');
    }

    $releaseLock();

    return taskFourFinishCastWorker($worker);
}

/**
 * @param  array{int, string, string, string}  $cast
 * @return array{process: resource, pipes: array<int, resource>, backend_pid: int, input: string}
 */
function taskFourStartCastWorker(array $cast): array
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
        [PHP_BINARY, base_path('tests/Support/task4_pg_cast_worker.php')],
        $descriptor,
        $pipes,
        base_path(),
        $environment,
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Unable to start an isolated PostgreSQL cast worker.');
    }

    $ready = trim((string) fgets($pipes[1]));

    if (! preg_match('/^READY:(\d+)$/', $ready, $matches)) {
        $error = trim((string) stream_get_contents($pipes[2]));
        proc_close($process);
        throw new RuntimeException('PostgreSQL worker readiness failed: '.$ready.' '.$error);
    }

    return [
        'process' => $process,
        'pipes' => $pipes,
        'backend_pid' => (int) $matches[1],
        'input' => json_encode($cast, JSON_THROW_ON_ERROR),
    ];
}

/** @param array{process: resource, pipes: array<int, resource>, backend_pid: int, input: string} $worker */
function taskFourFinishCastWorker(array $worker): string
{
    $line = trim((string) fgets($worker['pipes'][1]));
    $stderr = trim((string) stream_get_contents($worker['pipes'][2]));
    fclose($worker['pipes'][1]);
    fclose($worker['pipes'][2]);
    $exit = proc_close($worker['process']);

    if ($exit !== 0 || ! str_starts_with($line, 'RESULT:')) {
        throw new RuntimeException('PostgreSQL cast worker failed: '.$line.' '.$stderr);
    }

    return substr($line, strlen('RESULT:'));
}

function taskFourPgWindow(string $eventKey): VotingWindow
{
    return VotingWindow::on('task4_pg_a')->create([
        'event_key' => $eventKey,
        'opens_at' => now('UTC')->subDay(),
        'closes_at' => now('UTC')->addDay(),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function taskFourPgProject(string $slug): Project
{
    return Project::on('task4_pg_a')->create([
        'slug' => $slug,
        'team_name' => '[EQUIPO FICTICIO PG]',
        'project_name' => '[PROYECTO FICTICIO PG]',
        'island' => '[ISLA FICTICIA PG]',
        'summary' => '[RESUMEN FICTICIO PG]',
        'description' => '[DESCRIPCIÓN FICTICIA PG]',
        'display_order' => 1,
        'media_state' => 'none',
        'is_fictitious' => true,
        'is_published' => true,
    ]);
}

/** @return array{VoteVerification, string} */
function taskFourPgVerification(VotingWindow $window, string $emailHash, array $attributes = []): array
{
    $flow = 'task-four-pg-flow-'.Str::random(48);
    $verification = VoteVerification::on('task4_pg_a')->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $emailHash,
        'email_encrypted' => 'synthetic-pg@example.test',
        'flow_token_hash' => hash('sha256', $flow),
        'code_hash' => 'synthetic-code-hash',
        'ip_hash' => str_repeat('9', 64),
        'expires_at' => now('UTC')->addMinutes(10),
        'verified_at' => now('UTC')->subMinute(),
        'last_sent_at' => now('UTC')->subMinutes(2),
        'active_slot' => 1,
        ...$attributes,
    ]);

    return [$verification, $flow];
}
