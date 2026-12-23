<?php

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Voting\Casting\CastVote;
use App\Voting\Casting\CastVoteStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
        'voting.identity_key' => 'task-four-casting-test-key',
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('records one vote only from a verified unexpired flow and minimizes recoverable data atomically', function () {
    $window = taskFourOpenWindow();
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window);

    $result = app(CastVote::class)->execute(
        $window,
        $project->slug,
        $verification->public_id,
        $flowToken,
    );

    $vote = Vote::query()->sole();
    $verification->refresh();

    expect($result->status)->toBe(CastVoteStatus::Recorded)
        ->and($result->projectSlug)->toBe($project->slug)
        ->and($vote->voting_window_id)->toBe($window->id)
        ->and($vote->project_id)->toBe($project->id)
        ->and($vote->voter_identity_hash)->toBe($verification->email_hash)
        ->and($vote->verification_id)->toBe($verification->id)
        ->and($verification->used_at)->not->toBeNull()
        ->and($verification->active_slot)->toBeNull()
        ->and($verification->email_encrypted)->toBeNull()
        ->and($verification->code_hash)->toBeNull()
        ->and($verification->ip_hash)->toBeNull()
        ->and($verification->delivery_claim_token)->toBeNull()
        ->and($verification->delivery_claimed_at)->toBeNull()
        ->and($verification->flow_token_hash)->toBe(hash('sha256', $flowToken))
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::VoteCast)->count())->toBe(1);
});

it('rejects an unknown or unpublished candidature without consuming the verification', function (string $slug, bool $createUnpublished) {
    $window = taskFourOpenWindow();
    [$verification, $flowToken] = taskFourVerification($window);

    if ($createUnpublished) {
        taskFourProject(['slug' => $slug, 'is_published' => false]);
    }

    $result = app(CastVote::class)->execute(
        $window,
        $slug,
        $verification->public_id,
        $flowToken,
    );

    expect($result->status)->toBe(CastVoteStatus::ProjectUnavailable)
        ->and(Vote::query()->count())->toBe(0)
        ->and($verification->fresh()->used_at)->toBeNull()
        ->and($verification->fresh()->email_encrypted)->toBe('verified@example.test');
})->with([
    'unknown' => ['unknown-project', false],
    'unpublished' => ['unpublished-project', true],
]);

it('fails closed before opening and at or after closing', function (string $opensAt, ?string $closesAt) {
    $window = taskFourWindow($opensAt, $closesAt);
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window);

    $result = app(CastVote::class)->execute(
        $window,
        $project->slug,
        $verification->public_id,
        $flowToken,
    );

    expect($result->status)->toBe(CastVoteStatus::WindowUnavailable)
        ->and(Vote::query()->count())->toBe(0)
        ->and($verification->fresh()->used_at)->toBeNull();
})->with([
    'before opening' => ['2026-08-13 18:00:01 UTC', '2026-08-13 20:00:00 UTC'],
    'at closing' => ['2026-08-13 17:00:00 UTC', '2026-08-13 18:00:00 UTC'],
    'after closing' => ['2026-08-13 17:00:00 UTC', '2026-08-13 17:59:59 UTC'],
]);

it('rechecks the clock immediately before insert and rejects a confirmation that crosses closing', function () {
    $window = taskFourWindow('2026-08-13 17:00:00 UTC', '2026-08-13 18:00:01 UTC');
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window);
    $movedClock = false;

    DB::listen(function ($query) use (&$movedClock): void {
        if (! $movedClock && str_contains(strtolower($query->sql), 'vote_verifications')) {
            $movedClock = true;
            CarbonImmutable::setTestNow('2026-08-13 18:00:01 UTC');
        }
    });

    $result = app(CastVote::class)->execute(
        $window,
        $project->slug,
        $verification->public_id,
        $flowToken,
    );

    expect($movedClock)->toBeTrue()
        ->and($result->status)->toBe(CastVoteStatus::WindowUnavailable)
        ->and(Vote::query()->count())->toBe(0)
        ->and($verification->fresh()->used_at)->toBeNull();
});

it('does not accept a verification belonging to another exact voting window', function () {
    $window = taskFourOpenWindow('task-four-window-a');
    $otherWindow = taskFourOpenWindow('task-four-window-b');
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($otherWindow);

    $result = app(CastVote::class)->execute(
        $window,
        $project->slug,
        $verification->public_id,
        $flowToken,
    );

    expect($result->status)->toBe(CastVoteStatus::SessionExpired)
        ->and(Vote::query()->count())->toBe(0);
});

it('rejects an invalid flow secret without revealing whether the public identifier exists', function (string $publicId) {
    $window = taskFourOpenWindow();
    $project = taskFourProject();
    [$verification] = taskFourVerification($window);

    $result = app(CastVote::class)->execute(
        $window,
        $project->slug,
        $publicId === 'existing' ? $verification->public_id : (string) Str::uuid(),
        'invalid-flow-secret',
    );

    expect($result->status)->toBe(CastVoteStatus::SessionExpired)
        ->and(Vote::query()->count())->toBe(0);
})->with(['existing', 'unknown']);

it('requires the code to be verified before confirmation', function () {
    $window = taskFourOpenWindow();
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window, ['verified_at' => null]);

    $result = app(CastVote::class)->execute(
        $window,
        $project->slug,
        $verification->public_id,
        $flowToken,
    );

    expect($result->status)->toBe(CastVoteStatus::VerificationRequired)
        ->and(Vote::query()->count())->toBe(0)
        ->and($verification->fresh()->email_encrypted)->toBe('verified@example.test');
});

it('rejects an expired verification before inserting a vote', function () {
    $window = taskFourOpenWindow();
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window, [
        'expires_at' => CarbonImmutable::parse('2026-08-13 18:00:00 UTC'),
    ]);

    $result = app(CastVote::class)->execute($window, $project->slug, $verification->public_id, $flowToken);

    expect($result->status)->toBe(CastVoteStatus::VerificationExpired)
        ->and(Vote::query()->count())->toBe(0)
        ->and($verification->fresh()->email_encrypted)->toBe('verified@example.test');
});

it('rejects a consumed verification that has no exact vote', function () {
    $window = taskFourOpenWindow();
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window, [
        'used_at' => CarbonImmutable::parse('2026-08-13 17:59:59 UTC'),
    ]);

    $result = app(CastVote::class)->execute($window, $project->slug, $verification->public_id, $flowToken);

    expect($result->status)->toBe(CastVoteStatus::SessionExpired)
        ->and(Vote::query()->count())->toBe(0)
        ->and($verification->fresh()->email_encrypted)->toBe('verified@example.test');
});

it('treats a repeated confirmation with the same verification as idempotent success', function () {
    $window = taskFourOpenWindow();
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window);

    $first = app(CastVote::class)->execute($window, $project->slug, $verification->public_id, $flowToken);
    $second = app(CastVote::class)->execute($window, $project->slug, $verification->public_id, $flowToken);

    expect($first->status)->toBe(CastVoteStatus::Recorded)
        ->and($second->status)->toBe(CastVoteStatus::AlreadyRecorded)
        ->and($second->projectSlug)->toBe($project->slug)
        ->and(Vote::query()->count())->toBe(1)
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::VoteCast)->count())->toBe(1);
});

it('returns the recorded candidature on a replay that asks for a different project', function () {
    $window = taskFourOpenWindow();
    $recordedProject = taskFourProject(['slug' => 'recorded-project']);
    $tamperedProject = taskFourProject(['slug' => 'tampered-project', 'display_order' => 2]);
    [$verification, $flowToken] = taskFourVerification($window);

    expect(app(CastVote::class)->execute(
        $window,
        $recordedProject->slug,
        $verification->public_id,
        $flowToken,
    )->status)->toBe(CastVoteStatus::Recorded);

    $replay = app(CastVote::class)->execute(
        $window,
        $tamperedProject->slug,
        $verification->public_id,
        $flowToken,
    );

    expect($replay->status)->toBe(CastVoteStatus::AlreadyRecorded)
        ->and($replay->projectSlug)->toBe($recordedProject->slug)
        ->and(Vote::query()->sole()->project_id)->toBe($recordedProject->id);
});

it('translates the database identity constraint into already voted after mailbox verification', function () {
    $window = taskFourOpenWindow();
    $firstProject = taskFourProject(['slug' => 'first-project']);
    $secondProject = taskFourProject(['slug' => 'second-project', 'display_order' => 2]);
    [$firstVerification, $firstFlow] = taskFourVerification($window, ['active_slot' => null]);
    [$secondVerification, $secondFlow] = taskFourVerification($window, [
        'public_id' => (string) Str::uuid(),
        'active_slot' => null,
    ]);

    expect(app(CastVote::class)->execute(
        $window,
        $firstProject->slug,
        $firstVerification->public_id,
        $firstFlow,
    )->status)->toBe(CastVoteStatus::Recorded);

    $duplicate = app(CastVote::class)->execute(
        $window,
        $secondProject->slug,
        $secondVerification->public_id,
        $secondFlow,
    );

    expect($duplicate->status)->toBe(CastVoteStatus::AlreadyVoted)
        ->and(Vote::query()->count())->toBe(1)
        ->and($secondVerification->fresh()->used_at)->toBeNull()
        ->and($secondVerification->fresh()->active_slot)->toBeNull()
        ->and($secondVerification->fresh()->email_encrypted)->toBeNull()
        ->and($secondVerification->fresh()->flow_token_hash)->toBeNull()
        ->and($secondVerification->fresh()->code_hash)->toBeNull()
        ->and($secondVerification->fresh()->ip_hash)->toBeNull()
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::DuplicateVote)->count())->toBe(1);
});

it('rolls back both the vote and verification consumption when the audit write fails', function () {
    $window = taskFourOpenWindow();
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window);
    DB::statement(<<<'SQL'
        CREATE TRIGGER task_four_fail_vote_event
        BEFORE INSERT ON security_events
        WHEN NEW.event_type = 'vote_cast'
        BEGIN
            SELECT RAISE(ABORT, 'synthetic audit failure');
        END
    SQL);

    try {
        expect(fn () => app(CastVote::class)->execute(
            $window,
            $project->slug,
            $verification->public_id,
            $flowToken,
        ))->toThrow(QueryException::class);
    } finally {
        DB::statement('DROP TRIGGER task_four_fail_vote_event');
    }

    expect(Vote::query()->count())->toBe(0)
        ->and($verification->fresh()->used_at)->toBeNull()
        ->and($verification->fresh()->active_slot)->toBe(1)
        ->and($verification->fresh()->email_encrypted)->toBe('verified@example.test')
        ->and($verification->fresh()->code_hash)->toBe('synthetic-code-hash');
});
