<?php

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Voting\Casting\CastVote;
use Carbon\CarbonImmutable;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
        'voting.identity_key' => 'task-four-privacy-test-key',
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('keeps recoverable voter data out of votes results and audit metadata', function () {
    $window = taskFourOpenWindow('task-four-privacy');
    $project = taskFourProject();
    [$verification, $flowToken] = taskFourVerification($window);

    $result = app(CastVote::class)->execute(
        $window,
        $project->slug,
        $verification->public_id,
        $flowToken,
    );
    $vote = Vote::query()->sole();
    $event = SecurityEvent::query()->where('event_type', SecurityEventType::VoteCast)->sole();
    $serialized = json_encode([
        'result' => $result,
        'vote' => $vote,
        'event' => $event,
    ], JSON_THROW_ON_ERROR);

    expect($vote->getAttributes())->not->toHaveKey('email')
        ->and($vote->toArray())->not->toHaveKey('voter_identity_hash')
        ->and($event->toArray())->not->toHaveKey('verification_public_id')
        ->and($event->metadata)->toBeNull()
        ->and($serialized)->not->toContain($verification->public_id)
        ->and($serialized)->not->toContain('verified@example.test')
        ->and($serialized)->not->toContain(str_repeat('a', 64))
        ->and($serialized)->not->toContain(str_repeat('b', 64))
        ->and($serialized)->not->toContain('synthetic-code-hash')
        ->and($serialized)->not->toContain($flowToken);
});
