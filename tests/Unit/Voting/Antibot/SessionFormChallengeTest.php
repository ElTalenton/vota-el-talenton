<?php

use App\Voting\Antibot\SessionFormChallenge;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('f', 32)),
        'voting.antibot.min_age_seconds' => 3,
        'voting.antibot.max_age_minutes' => 30,
    ]);
    CarbonImmutable::setTestNow('2026-08-13 12:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('accepts an untampered session-bound form token after the minimum age', function () {
    $challenge = new SessionFormChallenge;
    $token = $challenge->issue('session-a');

    CarbonImmutable::setTestNow('2026-08-13 12:00:03 UTC');

    expect($challenge->passes($token, 'session-a', ''))->toBeTrue()
        ->and($challenge->passes($token, 'session-b', ''))->toBeFalse()
        ->and($challenge->passes($token.'x', 'session-a', ''))->toBeFalse();
});

it('rejects honeypots and tokens that are too young expired or future dated', function () {
    $challenge = new SessionFormChallenge;
    $token = $challenge->issue('session-a');

    expect($challenge->passes($token, 'session-a', 'filled'))->toBeFalse()
        ->and($challenge->passes($token, 'session-a', ''))->toBeFalse();

    CarbonImmutable::setTestNow('2026-08-13 12:31:00 UTC');
    expect($challenge->passes($token, 'session-a', ''))->toBeFalse();
});

it('logs the specific rejection reason without leaking submitted field values', function () {
    Log::spy();

    $challenge = new SessionFormChallenge;
    $token = $challenge->issue('session-a');

    $challenge->passes($token, 'session-a', 'https://spam.example');

    Log::shouldHaveReceived('info')
        ->once()
        ->with('registration.antibot_rejected', ['reason' => 'honeypot_filled']);
});
