#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Models\VotingWindow;
use App\Voting\Casting\CastVote;
use App\Voting\Casting\CastVoteStatus;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\RequestVerificationStatus;
use App\Voting\Verification\VerifyVotingCode;
use App\Voting\Verification\VerifyVotingStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\ProjectSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

const LOAD_MAX_VOTERS = 90;
const LOAD_MAX_CONCURRENCY = 6;
const LOAD_MAX_RATE_PER_SECOND = 2;
const LOAD_DATABASE_PATTERN = '/^el_talenton_task6_[0-9]{8}T[0-9]{6}Z_[0-9]+_[0-9a-f]{8}$/D';

/**
 * Exit without echoing configuration values, which may contain secrets.
 */
function refuse(string $message, int $status = 64): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit($status);
}

function boundedInteger(string $name, int $default, int $maximum): int
{
    $raw = getenv($name);

    if ($raw === false || $raw === '') {
        return $default;
    }

    $parsed = filter_var($raw, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => $maximum],
    ]);

    if (! is_int($parsed)) {
        refuse(sprintf('%s must be an integer from 1 to %d.', $name, $maximum));
    }

    return $parsed;
}

/** @return list<string> */
function fictitiousEmails(int $count): array
{
    $emails = [];

    for ($index = 1; $index <= $count; $index++) {
        $emails[] = sprintf('voter-%04d@example.test', $index);
    }

    return $emails;
}

function assertSafeExecutionEnvironment(): void
{
    if (! in_array(getenv('APP_ENV'), ['local', 'testing'], true)) {
        refuse('Refusing load execution: APP_ENV must be local or testing.');
    }

    if (getenv('DB_CONNECTION') !== 'pgsql') {
        refuse('Refusing load execution: DB_CONNECTION must be pgsql.');
    }

    if (getenv('DB_HOST') !== '/tmp') {
        refuse('Refusing load execution: PostgreSQL must use the local /tmp socket.');
    }

    if (getenv('DB_PORT') !== '5432') {
        refuse('Refusing load execution: PostgreSQL must use local port 5432.');
    }

    $database = getenv('DB_DATABASE');

    if (! is_string($database) || preg_match(LOAD_DATABASE_PATTERN, $database) !== 1) {
        refuse('Refusing load execution: database is not a Task 6 disposable database.');
    }

    if (getenv('VOTING_LOAD_CONFIRM') !== 'task6-disposable') {
        refuse('Refusing load execution: explicit disposable confirmation is missing.');
    }

    if (getenv('CACHE_STORE') !== 'database') {
        refuse('Refusing load execution: CACHE_STORE must be database.');
    }

    if (
        getenv('QUEUE_CONNECTION') !== 'sync'
        || getenv('SESSION_DRIVER') !== 'array'
        || getenv('MAIL_MAILER') !== 'array'
    ) {
        refuse('Refusing load execution: queue, session, and mail must use inert local drivers.');
    }

    $applicationKey = getenv('APP_KEY');
    $identityKey = getenv('VOTING_IDENTITY_KEY');
    $decodedApplicationKey = is_string($applicationKey) && str_starts_with($applicationKey, 'base64:')
        ? base64_decode(substr($applicationKey, 7), true)
        : false;

    if (
        ! is_string($decodedApplicationKey)
        || strlen($decodedApplicationKey) !== 32
        || ! is_string($identityKey)
        || preg_match('/^[0-9a-f]{64}$/D', $identityKey) !== 1
    ) {
        refuse('Refusing load execution: explicit ephemeral keys are required.');
    }

    $databaseUser = getenv('DB_USERNAME');

    if (! is_string($databaseUser) || $databaseUser === '') {
        refuse('Refusing load execution: an explicit local database role is required.');
    }

    foreach (['DB_URL', 'DB_PASSWORD', 'PGPASSWORD'] as $forbiddenVariable) {
        $value = getenv($forbiddenVariable);

        if ($value !== false && $value !== '') {
            refuse('Refusing load execution: inherited database credentials are not allowed.');
        }
    }
}

function bootApplication(): Application
{
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    /** @var Application $application */
    $application = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $application->make(Kernel::class)->bootstrap();

    return $application;
}

function assertSafeBootedRuntime(): void
{
    $expectedDatabase = (string) getenv('DB_DATABASE');

    if (DB::connection()->getDriverName() !== 'pgsql') {
        refuse('Refusing load execution: the booted database driver is not PostgreSQL.');
    }

    $currentDatabase = DB::scalar('select current_database()');

    if (! is_string($currentDatabase) || ! hash_equals($expectedDatabase, $currentDatabase)) {
        refuse('Refusing load execution: the connected database differs from the explicit disposable database.');
    }

    $serverAddress = DB::scalar('select inet_server_addr()');

    if ($serverAddress !== null) {
        refuse('Refusing load execution: PostgreSQL is not connected through a local socket.');
    }

    if (config('cache.default') !== 'database') {
        refuse('Refusing load execution: the booted cache store is not database.');
    }

    if (get_class(app('App\\Voting\\Verification\\VerificationCodeSender')) !== LocalVerificationCodeSender::class) {
        refuse('Refusing load execution: the local verification sender is not active.');
    }

    DB::statement("set time zone 'UTC'");
    DB::statement("set statement_timeout = '10s'");
    DB::statement("set lock_timeout = '5s'");
    DB::statement("set idle_in_transaction_session_timeout = '10s'");
}

/**
 * @param  list<float>  $values
 */
function percentile(array $values, float $quantile): float
{
    if ($values === []) {
        return 0.0;
    }

    sort($values, SORT_NUMERIC);
    $index = max(0, (int) ceil(count($values) * $quantile) - 1);

    return round($values[$index], 3);
}

/**
 * @param  list<float>  $values
 * @return array{p50_ms: float, p95_ms: float, p99_ms: float}
 */
function latencySummary(array $values): array
{
    return [
        'p50_ms' => percentile($values, 0.50),
        'p95_ms' => percentile($values, 0.95),
        'p99_ms' => percentile($values, 0.99),
    ];
}

/**
 * @param  callable(): mixed  $operation
 * @return array{mixed, float}
 */
function measured(callable $operation): array
{
    $startedAt = hrtime(true);
    $result = $operation();
    $duration = (hrtime(true) - $startedAt) / 1_000_000;

    return [$result, round($duration, 3)];
}

/**
 * @param  array<mixed, mixed>  $payload
 *
 * @phpstan-assert-if-true array{
 *   window_id: int,
 *   starts_at: float,
 *   rate_per_second: int,
 *   tasks: list<array{ordinal: int, project_slug: string}>
 * } $payload
 */
function validActorPayload(array $payload): bool
{
    if (
        ! is_int($payload['window_id'] ?? null)
        || ! is_float($payload['starts_at'] ?? null)
        || ! is_int($payload['rate_per_second'] ?? null)
        || ! is_array($payload['tasks'] ?? null)
        || ! array_is_list($payload['tasks'])
    ) {
        return false;
    }

    foreach ($payload['tasks'] as $task) {
        if (
            ! is_array($task)
            || ! is_int($task['ordinal'] ?? null)
            || ! is_string($task['project_slug'] ?? null)
        ) {
            return false;
        }
    }

    return true;
}

/**
 * @param array{
 *   window_id: int,
 *   starts_at: float,
 *   rate_per_second: int,
 *   tasks: list<array{ordinal: int, project_slug: string}>
 * } $payload
 * @return array{
 *   completed: int,
 *   failures: int,
 *   statuses: array<string, int>,
 *   latencies: array{request: list<float>, verify: list<float>, cast: list<float>},
 *   memory_peak_bytes: int
 * }
 */
function runActor(array $payload): array
{
    $window = VotingWindow::query()->find($payload['window_id']);

    if (! $window instanceof VotingWindow) {
        refuse('Load actor refused: disposable voting window is unavailable.', 70);
    }

    $requestCode = app(RequestVerificationCode::class);
    $verifyCode = app(VerifyVotingCode::class);
    $castVote = app(CastVote::class);
    $localSender = app(LocalVerificationCodeSender::class);
    $report = [
        'completed' => 0,
        'failures' => 0,
        'statuses' => [],
        'latencies' => ['request' => [], 'verify' => [], 'cast' => []],
        'memory_peak_bytes' => 0,
    ];

    foreach ($payload['tasks'] as $task) {
        $target = $payload['starts_at'] + (($task['ordinal'] - 1) / $payload['rate_per_second']);
        $delay = $target - microtime(true);

        if ($delay > 0) {
            usleep((int) min(PHP_INT_MAX, ceil($delay * 1_000_000)));
        }

        try {
            $ordinal = $task['ordinal'];
            $email = sprintf('voter-%04d@example.test', $ordinal);
            [$requested, $requestMs] = measured(fn () => $requestCode->execute(
                $window,
                $email,
            ));
            $report['latencies']['request'][] = $requestMs;
            $requestStatus = $requested->status->value;
            $report['statuses']['request:'.$requestStatus] = ($report['statuses']['request:'.$requestStatus] ?? 0) + 1;

            if (
                $requested->status !== RequestVerificationStatus::Accepted
                || ! is_string($requested->publicId)
                || ! is_string($requested->flowToken)
            ) {
                throw new RuntimeException('request-state');
            }

            $code = $localSender->consume($requested->publicId);

            if (! is_string($code)) {
                throw new RuntimeException('local-delivery-state');
            }

            [$verified, $verifyMs] = measured(fn () => $verifyCode->execute(
                $window,
                $requested->publicId,
                $requested->flowToken,
                $code,
            ));
            $report['latencies']['verify'][] = $verifyMs;
            $verifyStatus = $verified->status->value;
            $report['statuses']['verify:'.$verifyStatus] = ($report['statuses']['verify:'.$verifyStatus] ?? 0) + 1;

            if ($verified->status !== VerifyVotingStatus::Verified) {
                throw new RuntimeException('verify-state');
            }

            [$cast, $castMs] = measured(fn () => $castVote->execute(
                $window,
                $task['project_slug'],
                $requested->publicId,
                $requested->flowToken,
            ));
            $report['latencies']['cast'][] = $castMs;
            $castStatus = $cast->status->value;
            $report['statuses']['cast:'.$castStatus] = ($report['statuses']['cast:'.$castStatus] ?? 0) + 1;

            if ($cast->status !== CastVoteStatus::Recorded) {
                throw new RuntimeException('cast-state');
            }

            $report['completed']++;
        } catch (Throwable) {
            $report['failures']++;
        }
    }

    $report['memory_peak_bytes'] = memory_get_peak_usage(true);

    return $report;
}

/**
 * @param  list<string>  $projectSlugs
 * @return array<string, mixed>
 */
function runCoordinator(int $voters, int $concurrency, int $ratePerSecond, array $projectSlugs): array
{
    $runId = bin2hex(random_bytes(8));
    $window = VotingWindow::query()->create([
        'event_key' => 'task6-load-'.$runId,
        'opens_at' => CarbonImmutable::now('UTC')->subMinute(),
        'closes_at' => CarbonImmutable::now('UTC')->addHour(),
        'timezone' => 'Atlantic/Canary',
    ]);
    $workerCount = min($concurrency, $voters);
    $tasks = array_fill(0, $workerCount, []);

    for ($ordinal = 1; $ordinal <= $voters; $ordinal++) {
        $tasks[($ordinal - 1) % $workerCount][] = [
            'ordinal' => $ordinal,
            'project_slug' => $projectSlugs[($ordinal - 1) % count($projectSlugs)],
        ];
    }

    $startsAt = microtime(true) + 0.75;
    $processes = [];
    $projectRoot = dirname(__DIR__, 2);
    $timeout = max(30, (int) ceil($voters / $ratePerSecond) + 30);

    foreach ($tasks as $workerTasks) {
        $process = new Process(
            [PHP_BINARY, __FILE__, '--actor'],
            $projectRoot,
            ['VOTING_LOAD_ACTOR' => '1'],
        );
        $process->setInput(json_encode([
            'window_id' => $window->id,
            'starts_at' => $startsAt,
            'rate_per_second' => $ratePerSecond,
            'tasks' => $workerTasks,
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout($timeout);
        $process->start();
        $processes[] = $process;
    }

    $actorReports = [];

    foreach ($processes as $process) {
        $process->wait();

        if (! $process->isSuccessful()) {
            refuse('Local load actor failed without exposing request data.', 70);
        }

        $decoded = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            refuse('Local load actor returned an invalid aggregate report.', 70);
        }

        $actorReports[] = $decoded;
    }

    /** @var list<float> $requestLatencies */
    $requestLatencies = [];
    /** @var list<float> $verifyLatencies */
    $verifyLatencies = [];
    /** @var list<float> $castLatencies */
    $castLatencies = [];
    $statuses = [];
    $completed = 0;
    $failures = 0;
    $memoryPeak = 0;

    foreach ($actorReports as $report) {
        $completed += (int) ($report['completed'] ?? 0);
        $failures += (int) ($report['failures'] ?? 0);
        $memoryPeak = max($memoryPeak, (int) ($report['memory_peak_bytes'] ?? 0));
        foreach (($report['latencies']['request'] ?? []) as $latency) {
            if (is_float($latency) || is_int($latency)) {
                $requestLatencies[] = (float) $latency;
            }
        }

        foreach (($report['latencies']['verify'] ?? []) as $latency) {
            if (is_float($latency) || is_int($latency)) {
                $verifyLatencies[] = (float) $latency;
            }
        }

        foreach (($report['latencies']['cast'] ?? []) as $latency) {
            if (is_float($latency) || is_int($latency)) {
                $castLatencies[] = (float) $latency;
            }
        }

        foreach (($report['statuses'] ?? []) as $status => $count) {
            $statuses[$status] = ($statuses[$status] ?? 0) + (int) $count;
        }
    }

    ksort($statuses);
    $actualVotes = Vote::query()->where('voting_window_id', $window->id)->count();
    $eventCount = SecurityEvent::query()->where('voting_window_id', $window->id)->count();

    return [
        'mode' => 'execute',
        'dry_run' => false,
        'target' => 'direct-laravel-actions',
        'external_requests' => 0,
        'real_emails' => 0,
        'voters' => $voters,
        'concurrency' => $workerCount,
        'rate_per_second' => $ratePerSecond,
        'completed' => $completed,
        'failures' => $failures,
        'expected_votes' => $voters,
        'actual_votes' => $actualVotes,
        'security_events' => $eventCount,
        'statuses' => $statuses,
        'latencies' => [
            'request' => latencySummary($requestLatencies),
            'verify' => latencySummary($verifyLatencies),
            'cast' => latencySummary($castLatencies),
        ],
        'worker_memory_peak_bytes' => $memoryPeak,
        'passed' => $failures === 0 && $completed === $voters && $actualVotes === $voters,
    ];
}

$voters = boundedInteger('VOTING_LOAD_VOTERS', 9, LOAD_MAX_VOTERS);
$concurrency = boundedInteger('VOTING_LOAD_CONCURRENCY', 1, LOAD_MAX_CONCURRENCY);
$ratePerSecond = boundedInteger('VOTING_LOAD_RATE_PER_SECOND', 1, LOAD_MAX_RATE_PER_SECOND);
$emails = fictitiousEmails($voters);
$arguments = $_SERVER['argv'] ?? [];
$preflight = in_array('--preflight', $arguments, true);
$actor = in_array('--actor', $arguments, true);
$execute = $preflight || $actor || in_array('--execute', $arguments, true);

if (! $execute) {
    echo json_encode([
        'mode' => 'plan',
        'dry_run' => true,
        'voters' => $voters,
        'concurrency' => $concurrency,
        'rate_per_second' => $ratePerSecond,
        'dataset_sha256' => hash('sha256', implode("\n", $emails)),
        'dataset_preview' => array_slice($emails, 0, 3),
        'external_requests' => 0,
        'real_emails' => 0,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;

    exit(0);
}

assertSafeExecutionEnvironment();
bootApplication();
assertSafeBootedRuntime();

if ($preflight) {
    exit(0);
}

if ($actor) {
    $input = stream_get_contents(STDIN);
    $payload = is_string($input)
        ? json_decode($input, true, flags: JSON_THROW_ON_ERROR)
        : null;

    if (! is_array($payload) || getenv('VOTING_LOAD_ACTOR') !== '1' || ! validActorPayload($payload)) {
        refuse('Load actor refused: coordinator input is missing.', 64);
    }

    echo json_encode(runActor($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(0);
}

(new ProjectSeeder)->run();
$projects = Project::query()
    ->published()
    ->orderedForDisplay()
    ->limit(9)
    ->pluck('slug')
    ->all();

if (
    count($projects) !== 9
    || array_is_list($projects) === false
    || array_filter($projects, fn ($slug): bool => ! is_string($slug) || $slug === '') !== []
) {
    refuse('Refusing load execution: exactly nine published projects from the seeder are required.', 70);
}

$report = runCoordinator($voters, $concurrency, $ratePerSecond, $projects);
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;

exit($report['passed'] === true ? 0 : 1);
