<?php

use App\Models\Vote;
use App\Voting\Casting\CastVote;
use App\Voting\Casting\CastVoteStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
        'voting.identity_key' => 'task-four-concurrency-test-key',
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('keeps one row when two confirmations reuse the same verification', function () {
    $window = taskFourOpenWindow('task-four-double-submit');
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window);

    $results = [
        app(CastVote::class)->execute($window, $project->slug, $verification->public_id, $flowToken),
        app(CastVote::class)->execute($window, $project->slug, $verification->public_id, $flowToken),
    ];

    expect(collect($results)->pluck('status')->all())->toBe([
        CastVoteStatus::Recorded,
        CastVoteStatus::AlreadyRecorded,
    ])->and(Vote::query()->count())->toBe(1);
});

it('retains database constraints as the final authority for identity and verification uniqueness', function () {
    $window = taskFourOpenWindow('task-four-constraints');
    $project = taskFourProject();
    [$firstVerification] = taskFourVerification($window, ['active_slot' => null]);
    [$secondVerification] = taskFourVerification($window, ['active_slot' => null]);

    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('d', 64),
        'verification_id' => $firstVerification->id,
    ]);

    expect(fn () => Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('d', 64),
        'verification_id' => $secondVerification->id,
    ]))->toThrow(QueryException::class)
        ->and(fn () => Vote::query()->create([
            'voting_window_id' => $window->id,
            'project_id' => $project->id,
            'voter_identity_hash' => str_repeat('e', 64),
            'verification_id' => $firstVerification->id,
        ]))->toThrow(QueryException::class);
});
