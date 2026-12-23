<?php

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\VotingWindow;
use App\Voting\Admin\VotingMetricsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

if (getenv('VOTING_TEST_PG_DATABASE') === false) {
    return;
}

uses(TestCase::class);

beforeEach(function () {
    if (! extension_loaded('pdo_pgsql')) {
        test()->fail('The explicit Task 5 PostgreSQL migration harness requires pdo_pgsql.');
    }

    $database = (string) getenv('VOTING_TEST_PG_DATABASE');

    if (! str_starts_with($database, 'el_talenton_task5_')) {
        test()->fail('VOTING_TEST_PG_DATABASE must begin with el_talenton_task5_.');
    }

    Config::set('database.connections.task5_roundtrip_pgsql', [
        ...Config::get('database.connections.pgsql'),
        'database' => $database,
        'application_name' => 'talenton-task5-migration-roundtrip',
    ]);
    DB::purge('task5_roundtrip_pgsql');
    DB::setDefaultConnection('task5_roundtrip_pgsql');
    Schema::connection('task5_roundtrip_pgsql')->dropAllTables();
});

afterEach(function () {
    Schema::connection('task5_roundtrip_pgsql')->dropAllTables();
    DB::disconnect('task5_roundtrip_pgsql');
    DB::setDefaultConnection('sqlite');
    Config::set('database.connections.task5_roundtrip_pgsql', null);
});

it('round trips the security event context migration on PostgreSQL', function () {
    expect(Artisan::call('migrate', [
        '--database' => 'task5_roundtrip_pgsql',
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::connection('task5_roundtrip_pgsql')->hasColumns('security_events', [
            'voting_window_id',
            'actor_user_id',
        ]))->toBeTrue();

    expect(Artisan::call('migrate:rollback', [
        '--database' => 'task5_roundtrip_pgsql',
        '--step' => 1,
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::connection('task5_roundtrip_pgsql')->hasColumns('security_events', [
            'event_type',
            'verification_public_id',
            'ip_hash',
            'metadata',
        ]))->toBeTrue()
        ->and(Schema::connection('task5_roundtrip_pgsql')->hasColumn('security_events', 'voting_window_id'))->toBeFalse()
        ->and(Schema::connection('task5_roundtrip_pgsql')->hasColumn('security_events', 'actor_user_id'))->toBeFalse();

    expect(Artisan::call('migrate', [
        '--database' => 'task5_roundtrip_pgsql',
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::connection('task5_roundtrip_pgsql')->hasColumns('security_events', [
            'voting_window_id',
            'actor_user_id',
        ]))->toBeTrue();
});

it('keeps the PostgreSQL rolling boundary exact during Canary daylight saving time', function () {
    Artisan::call('migrate', [
        '--database' => 'task5_roundtrip_pgsql',
        '--force' => true,
    ]);
    DB::statement("SET TIME ZONE 'Atlantic/Canary'");
    config(['voting.window.event_key' => 'task-five-pg-metrics']);
    $window = VotingWindow::query()->create([
        'event_key' => 'task-five-pg-metrics',
        'opens_at' => '2026-07-14 17:00:00 UTC',
        'closes_at' => '2026-07-16 20:00:00 UTC',
        'timezone' => 'Atlantic/Canary',
    ]);

    foreach ([
        '2026-07-14 19:00:00 UTC',
        '2026-07-14 18:00:00 UTC',
        '2026-07-14 17:59:59 UTC',
    ] as $createdAt) {
        $event = SecurityEvent::query()->create([
            'voting_window_id' => $window->id,
            'event_type' => SecurityEventType::VerificationRequested,
        ]);
        $event->forceFill(['created_at' => CarbonImmutable::parse($createdAt)])->save();
    }

    $snapshot = app(VotingMetricsRepository::class)->snapshot(
        CarbonImmutable::parse('2026-07-15 18:00:00 UTC'),
    );

    expect(DB::scalar('SHOW TIME ZONE'))->toBe('Atlantic/Canary')
        ->and($snapshot->verificationRequests)->toBe(2)
        ->and($snapshot->operationalPeriodStartsAtUtc->toIso8601String())->toBe('2026-07-14T18:00:00+00:00');
});
