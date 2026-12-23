<?php

use App\Enums\VotingWindowStatus;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\NeutralVerificationControls;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\RequestVerificationStatus;
use App\Voting\Verification\VerificationCodeSender;
use App\Voting\Verification\VerifyVotingCode;
use App\Voting\Verification\VerifyVotingStatus;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

if (getenv('VOTING_TEST_PG_DATABASE') === false) {
    return;
}

beforeEach(function () {
    if (! extension_loaded('pdo_pgsql')) {
        test()->fail('The explicit PostgreSQL harness requires pdo_pgsql.');
    }

    $database = (string) getenv('VOTING_TEST_PG_DATABASE');

    if (! str_starts_with($database, 'el_talenton_task3_') && ! str_starts_with($database, 'el_talenton_task6_')) {
        test()->fail('VOTING_TEST_PG_DATABASE must be a Task 3 or Gate 2 disposable database.');
    }

    $base = Config::get('database.connections.pgsql');
    Config::set('database.connections.task3_pg_a', [...$base, 'database' => $database]);
    Config::set('database.connections.task3_pg_b', [...$base, 'database' => $database]);
    DB::purge('task3_pg_a');
    DB::purge('task3_pg_b');
    expect(DB::connection('task3_pg_a')->getDriverName())->toBe('pgsql')
        ->and(DB::connection('task3_pg_b')->getDriverName())->toBe('pgsql');
    DB::setDefaultConnection('task3_pg_a');
    Artisan::call('migrate', ['--database' => 'task3_pg_a', '--force' => true]);
    taskThreeResetPostgresTables($database);
    DB::setDefaultConnection('task3_pg_a');
    config([
        'voting.identity_key' => 'task-three-pg-test-key',
        'voting.rate_limits.request_email.max_attempts' => 50,
        'voting.rate_limits.verify_email.max_attempts' => 50,
    ]);
    Cache::flush();
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    DB::disconnect('task3_pg_a');
    DB::disconnect('task3_pg_b');
    DB::setDefaultConnection('sqlite');
});

function taskThreeResetPostgresTables(string $expectedDatabase): void
{
    $connection = DB::connection('task3_pg_a');

    expect($connection->scalar('select current_database()'))->toBe($expectedDatabase);

    $connection->unprepared(<<<'SQL'
        TRUNCATE TABLE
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

it('serializes the fifth and sixth wrong attempts across two PostgreSQL connections', function () {
    $window = DB::connection('task3_pg_a')->table('voting_windows')->insertGetId([
        'event_key' => 'task3-pg-attempts',
        'opens_at' => CarbonImmutable::now('UTC')->subDay(),
        'closes_at' => CarbonImmutable::now('UTC')->addDay(),
        'timezone' => 'Atlantic/Canary',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $model = VotingWindow::on('task3_pg_a')->findOrFail($window);
    expect(app(VotingWindowService::class)->status($model))->toBe(VotingWindowStatus::Open)
        ->and(DB::getDefaultConnection())->toBe('task3_pg_a')
        ->and(VotingWindow::query()->find($window))->not->toBeNull();
    $flow = app(RequestVerificationCode::class)->execute(
        $model,
        'pg-attempts@example.test',
    );

    expect($flow->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($flow->publicId)->not->toBeNull();

    VoteVerification::on('task3_pg_a')->where('public_id', $flow->publicId)->update(['attempt_count' => 4]);

    DB::setDefaultConnection('task3_pg_a');
    $fifth = app(VerifyVotingCode::class)->execute(
        $model,
        (string) $flow->publicId,
        (string) $flow->flowToken,
        '999999',
    );
    DB::setDefaultConnection('task3_pg_b');
    $sixth = app(VerifyVotingCode::class)->execute(
        $model,
        (string) $flow->publicId,
        (string) $flow->flowToken,
        '999999',
    );
    $latest = VoteVerification::on('task3_pg_b')->where('public_id', $flow->publicId)->sole();

    expect($fifth->status)->toBe(VerifyVotingStatus::AttemptsExhausted)
        ->and($sixth->status)->toBe(VerifyVotingStatus::AttemptsExhausted)
        ->and($latest->attempt_count)->toBe(5)
        ->and($latest->code_hash)->toBeNull();
});

it('keeps two-connection resends monotonic and permits only the latest code on PostgreSQL', function () {
    $window = VotingWindow::on('task3_pg_a')->create([
        'event_key' => 'task3-pg-resend',
        'opens_at' => CarbonImmutable::now('UTC')->subDay(),
        'closes_at' => CarbonImmutable::now('UTC')->addDay(),
        'timezone' => 'Atlantic/Canary',
    ]);
    $email = 'pg-resend@example.test';
    DB::setDefaultConnection('task3_pg_a');
    $flow = app(RequestVerificationCode::class)->execute(
        $window,
        $email,
    );
    $firstCode = (string) app(LocalVerificationCodeSender::class)->peek((string) $flow->publicId);
    VoteVerification::on('task3_pg_a')->where('public_id', $flow->publicId)->update([
        'last_sent_at' => CarbonImmutable::now('UTC')->subMinutes(2),
    ]);
    $secondFlow = app(RequestVerificationCode::class)->execute(
        $window,
        $email,
        $flow->publicId,
        $flow->flowToken,
    );
    $secondCode = (string) app(LocalVerificationCodeSender::class)->peek((string) $flow->publicId);
    VoteVerification::on('task3_pg_a')->where('public_id', $flow->publicId)->update([
        'last_sent_at' => CarbonImmutable::now('UTC')->subMinutes(2),
    ]);
    DB::setDefaultConnection('task3_pg_b');
    $thirdFlow = app(RequestVerificationCode::class)->execute(
        $window,
        $email,
        $flow->publicId,
        $flow->flowToken,
    );
    $thirdCode = (string) app(LocalVerificationCodeSender::class)->peek((string) $flow->publicId);
    $oldResult = app(VerifyVotingCode::class)->execute(
        $window,
        (string) $flow->publicId,
        (string) $flow->flowToken,
        $firstCode,
    );
    $latestResult = app(VerifyVotingCode::class)->execute(
        $window,
        (string) $flow->publicId,
        (string) $flow->flowToken,
        $thirdCode,
    );
    $latest = VoteVerification::on('task3_pg_b')->where('public_id', $flow->publicId)->sole();

    expect($flow->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($secondFlow->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($thirdFlow->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($oldResult->status)->toBe(VerifyVotingStatus::InvalidCode)
        ->and($latestResult->status)->toBe(VerifyVotingStatus::Verified)
        ->and($firstCode)->not->toBe($secondCode)
        ->and($secondCode)->not->toBe($thirdCode)
        ->and($latest->code_generation)->toBe(3)
        ->and($latest->resend_count)->toBe(2)
        ->and($latest->verified_at)->not->toBeNull();
});

it('enforces one active verification per window and email in PostgreSQL', function () {
    $window = VotingWindow::on('task3_pg_a')->create([
        'event_key' => 'task3-pg-active-slot',
        'opens_at' => CarbonImmutable::now('UTC')->subDay(),
        'closes_at' => CarbonImmutable::now('UTC')->addDay(),
        'timezone' => 'Atlantic/Canary',
    ]);
    $attributes = [
        'voting_window_id' => $window->id,
        'email_hash' => str_repeat('a', 64),
        'email_encrypted' => 'active-slot@example.test',
        'flow_token_hash' => str_repeat('b', 64),
        'code_hash' => str_repeat('c', 64),
        'ip_hash' => str_repeat('d', 64),
        'expires_at' => now()->addMinutes(10),
        'last_sent_at' => now(),
        'active_slot' => 1,
    ];

    VoteVerification::on('task3_pg_a')->create([
        ...$attributes,
        'public_id' => (string) Str::uuid(),
    ]);

    expect(fn () => VoteVerification::on('task3_pg_b')->create([
        ...$attributes,
        'public_id' => (string) Str::uuid(),
    ]))->toThrow(QueryException::class);

    VoteVerification::on('task3_pg_a')->where('email_hash', str_repeat('a', 64))->update(['active_slot' => null]);
    VoteVerification::on('task3_pg_b')->create([
        ...$attributes,
        'public_id' => (string) Str::uuid(),
    ]);

    expect(VoteVerification::on('task3_pg_a')->where('active_slot', 1)->count())->toBe(1);
});

it('uses shared PostgreSQL window locks in every verification reader transaction', function () {
    $window = VotingWindow::on('task3_pg_a')->create([
        'event_key' => 'task3-pg-window-readers',
        'opens_at' => CarbonImmutable::now('UTC')->subDay(),
        'closes_at' => CarbonImmutable::now('UTC')->addDay(),
        'timezone' => 'Atlantic/Canary',
    ]);
    $queries = [];
    DB::connection('task3_pg_a')->listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });
    $assertLatestWindowLockIsShared = function () use (&$queries): void {
        $windowLocks = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'from "voting_windows"')
                && (str_contains($sql, 'for update') || str_contains($sql, 'for share')),
        ));

        expect($windowLocks)->toHaveCount(1)
            ->and($windowLocks[0])->toContain('for share')->not->toContain('for update');
        $queries = [];
    };

    $request = app(RequestVerificationCode::class)->execute(
        $window,
        'pg-window-reader@example.test',
    );
    $assertLatestWindowLockIsShared();

    app(VerifyVotingCode::class)->execute(
        $window,
        (string) $request->publicId,
        (string) $request->flowToken,
        '999999',
    );
    $assertLatestWindowLockIsShared();

    $neutral = app(NeutralVerificationControls::class);
    $state = $neutral->create($window, Hash::make('123456'));
    $assertLatestWindowLockIsShared();

    CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinutes(2));
    $neutral->resend(
        $window,
        $state->decoyId,
    );
    $assertLatestWindowLockIsShared();

    $neutral->submit($window, $state->decoyId, '999999');
    $assertLatestWindowLockIsShared();
});

it('allows concurrent shared window readers while blocking an exclusive PostgreSQL writer', function () {
    $window = VotingWindow::on('task3_pg_a')->create([
        'event_key' => 'task3-pg-window-lock-compatibility',
        'opens_at' => CarbonImmutable::now('UTC')->subDay(),
        'closes_at' => CarbonImmutable::now('UTC')->addDay(),
        'timezone' => 'Atlantic/Canary',
    ]);
    $readerA = DB::connection('task3_pg_a');
    $readerB = DB::connection('task3_pg_b');
    $readerA->beginTransaction();

    try {
        VotingWindow::on('task3_pg_a')->whereKey($window->id)->sharedLock()->sole();
        $readerB->beginTransaction();

        try {
            $readerB->statement("set local lock_timeout = '100ms'");
            VotingWindow::on('task3_pg_b')->whereKey($window->id)->sharedLock()->sole();

            expect(fn () => VotingWindow::on('task3_pg_b')
                ->whereKey($window->id)
                ->lockForUpdate()
                ->sole())->toThrow(QueryException::class);
        } finally {
            $readerB->rollBack();
        }
    } finally {
        $readerA->rollBack();
    }
});
