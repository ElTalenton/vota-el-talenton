<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

it('round trips the security event context migration on SQLite', function () {
    $database = tempnam(sys_get_temp_dir(), 'talenton-task5-sqlite-');

    if ($database === false) {
        throw new RuntimeException('Unable to create the disposable SQLite database.');
    }

    Config::set('database.connections.task5_roundtrip_sqlite', [
        ...Config::get('database.connections.sqlite'),
        'database' => $database,
        'foreign_key_constraints' => true,
    ]);
    DB::purge('task5_roundtrip_sqlite');

    // Only run migrations up to and including the security-event context
    // migration under test, so a "step 1" rollback below always targets it
    // regardless of any migrations added later in the repository's history.
    $migrationsThroughBindStep = collect(glob(database_path('migrations/*.php')))
        ->filter(fn (string $path): bool => basename($path) <= '2026_08_14_000000_bind_security_events_to_voting_windows.php')
        ->map(fn (string $path): string => 'database/migrations/'.basename($path))
        ->sort()
        ->values()
        ->all();

    try {
        expect(Artisan::call('migrate', [
            '--database' => 'task5_roundtrip_sqlite',
            '--path' => $migrationsThroughBindStep,
            '--realpath' => false,
            '--force' => true,
        ]))->toBe(0)
            ->and(Schema::connection('task5_roundtrip_sqlite')->hasColumns('security_events', [
                'voting_window_id',
                'actor_user_id',
            ]))->toBeTrue();

        expect(Artisan::call('migrate:rollback', [
            '--database' => 'task5_roundtrip_sqlite',
            '--step' => 1,
            '--force' => true,
        ]))->toBe(0)
            ->and(Schema::connection('task5_roundtrip_sqlite')->hasColumns('security_events', [
                'event_type',
                'verification_public_id',
                'ip_hash',
                'metadata',
            ]))->toBeTrue()
            ->and(Schema::connection('task5_roundtrip_sqlite')->hasColumn('security_events', 'voting_window_id'))->toBeFalse()
            ->and(Schema::connection('task5_roundtrip_sqlite')->hasColumn('security_events', 'actor_user_id'))->toBeFalse();

        expect(Artisan::call('migrate', [
            '--database' => 'task5_roundtrip_sqlite',
            '--path' => $migrationsThroughBindStep,
            '--realpath' => false,
            '--force' => true,
        ]))->toBe(0)
            ->and(Schema::connection('task5_roundtrip_sqlite')->hasColumns('security_events', [
                'voting_window_id',
                'actor_user_id',
            ]))->toBeTrue();
    } finally {
        DB::disconnect('task5_roundtrip_sqlite');
        Config::set('database.connections.task5_roundtrip_sqlite', null);
        @unlink($database);
    }
});
