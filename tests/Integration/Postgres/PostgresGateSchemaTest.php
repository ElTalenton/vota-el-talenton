<?php

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

if (getenv('VOTING_TEST_PG_DATABASE') === false) {
    return;
}

uses(TestCase::class);

it('proves the disposable database identity and bounded PostgreSQL session', function () {
    $expectedDatabase = (string) getenv('VOTING_TEST_PG_DATABASE');

    expect($expectedDatabase)->toMatch('/^el_talenton_task6_[0-9]{8}T[0-9]{6}Z_[0-9]+_[0-9a-f]{8}$/')
        ->and(DB::getDriverName())->toBe('pgsql')
        ->and(DB::scalar('select current_database()'))->toBe($expectedDatabase)
        ->and(DB::scalar('select current_schema()'))->toBe('public')
        ->and(DB::scalar('show timezone'))->toBe('UTC')
        ->and(DB::scalar('show statement_timeout'))->toBe('10s')
        ->and(DB::scalar('show lock_timeout'))->toBe('5s')
        ->and(DB::scalar('show idle_in_transaction_session_timeout'))->toBe('10s');
});

it('observes the voting uniqueness and restrictive foreign key constraints', function () {
    $constraintNames = [
        'voting_windows_event_key_unique',
        'vote_verifications_active_unique',
        'votes_window_identity_unique',
        'votes_verification_unique',
        'vote_verifications_window_foreign',
        'votes_window_foreign',
        'votes_project_foreign',
        'votes_verification_window_foreign',
    ];
    $constraints = DB::table('pg_constraint')
        ->select(['conname', 'contype', 'confdeltype'])
        ->whereRaw("connamespace = 'public'::regnamespace")
        ->whereIn('conname', $constraintNames)
        ->get()
        ->keyBy('conname');

    expect($constraints)->toHaveCount(8);

    foreach (array_slice($constraintNames, 0, 4) as $constraintName) {
        expect($constraints->get($constraintName)?->contype)->toBe('u');
    }

    foreach (array_slice($constraintNames, 4) as $constraintName) {
        expect($constraints->get($constraintName)?->contype)->toBe('f')
            ->and($constraints->get($constraintName)?->confdeltype)->toBe('r');
    }
});

it('stores voting instants as PostgreSQL timestamp with time zone columns', function () {
    $expectedColumns = [
        'voting_windows.opens_at',
        'voting_windows.closes_at',
        'vote_verifications.expires_at',
        'vote_verifications.verified_at',
        'vote_verifications.used_at',
        'vote_verifications.last_sent_at',
        'votes.created_at',
        'security_events.created_at',
    ];
    $columns = DB::table('information_schema.columns')
        ->select(['table_name', 'column_name', 'data_type'])
        ->where('table_schema', 'public')
        ->where(function ($query) use ($expectedColumns): void {
            foreach ($expectedColumns as $index => $qualifiedColumn) {
                [$table, $column] = explode('.', $qualifiedColumn, 2);
                $method = $index === 0 ? 'where' : 'orWhere';
                $query->{$method}(function ($columnQuery) use ($table, $column): void {
                    $columnQuery->where('table_name', $table)->where('column_name', $column);
                });
            }
        })
        ->get()
        ->mapWithKeys(fn ($column): array => [
            $column->table_name.'.'.$column->column_name => $column->data_type,
        ])
        ->all();

    expect($columns)->toHaveCount(8);

    foreach ($expectedColumns as $qualifiedColumn) {
        expect($columns[$qualifiedColumn] ?? null)->toBe('timestamp with time zone');
    }
});

it('enforces restrictive persisted popular-result constraints', function () {
    $constraintNames = [
        'popular_vote_results_window_unique',
        'popular_vote_results_window_foreign',
        'popular_vote_results_winner_project_foreign',
        'popular_vote_results_computed_by_user_foreign',
        'popular_vote_results_published_by_user_foreign',
        'popular_vote_result_entries_result_project_unique',
        'popular_vote_result_entries_result_foreign',
        'popular_vote_result_entries_project_foreign',
    ];
    $constraints = DB::table('pg_constraint')
        ->select(['conname', 'contype', 'confdeltype'])
        ->whereRaw("connamespace = 'public'::regnamespace")
        ->whereIn('conname', $constraintNames)
        ->get()
        ->keyBy('conname');

    expect($constraints)->toHaveCount(count($constraintNames));

    foreach (['popular_vote_results_window_unique', 'popular_vote_result_entries_result_project_unique'] as $constraintName) {
        expect($constraints->get($constraintName)?->contype)->toBe('u');
    }

    foreach (array_slice($constraintNames, 1) as $constraintName) {
        if (in_array($constraintName, ['popular_vote_results_window_unique', 'popular_vote_result_entries_result_project_unique'], true)) {
            continue;
        }

        expect($constraints->get($constraintName)?->contype)->toBe('f')
            ->and($constraints->get($constraintName)?->confdeltype)->toBe('r');
    }
});

it('stores popular result vote totals as a PostgreSQL bigint', function () {
    $column = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'popular_vote_results')
        ->where('column_name', 'total_valid_votes')
        ->value('data_type');

    expect($column)->toBe('bigint');
});

it('installs PostgreSQL result-state checks and immutable snapshot triggers', function () {
    $checks = DB::table('pg_constraint')
        ->whereRaw("connamespace = 'public'::regnamespace")
        ->whereIn('conname', [
            'popular_vote_results_state_check',
            'popular_vote_results_publication_check',
        ])
        ->pluck('contype', 'conname');
    $triggers = DB::table('pg_trigger')
        ->where('tgisinternal', false)
        ->whereIn('tgname', [
            'popular_vote_results_immutable_trigger',
            'popular_vote_result_entries_immutable_trigger',
        ])
        ->pluck('tgname')
        ->all();

    expect($checks->sortKeys()->all())->toBe([
        'popular_vote_results_publication_check' => 'c',
        'popular_vote_results_state_check' => 'c',
    ])->and($triggers)->toHaveCount(2);
});
