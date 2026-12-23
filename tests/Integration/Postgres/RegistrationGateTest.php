<?php

use App\Models\EventRegistration;
use App\Registration\SubmitEventRegistration;
use App\Registration\SubmitRegistrationStatus;
use App\Voting\Antibot\BotChallenge;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

if (getenv('VOTING_TEST_PG_DATABASE') === false) {
    return;
}

uses(TestCase::class);

beforeEach(function () {
    config([
        'registration.identity_key' => 'registration-postgres-gate-key',
        'registration.event.key' => 'talenton-2026-final',
        'registration.rate_limits.submit_email' => ['max_attempts' => 50, 'decay_minutes' => 15],
        'registration.rate_limits.submit_ip' => ['max_attempts' => 50, 'decay_minutes' => 15],
        'voting.antibot.min_age_seconds' => 0,
    ]);
    Cache::flush();
});

it('translates a real PostgreSQL unique-constraint violation into an idempotent AlreadyRegistered result', function () {
    $binding = 'pg-gate-registration-binding';
    $token = app(BotChallenge::class)->issue($binding);
    $action = app(SubmitEventRegistration::class);

    $first = $action->execute(
        fullName: 'Gate Uno',
        email: 'gate-duplicate@example.com',
        phone: '+34600000010',
        photoVideoConsent: true,
        newsletterOptIn: false,
        ipAddress: '198.51.100.10',
        formChallengeToken: $token,
        sessionBinding: $binding,
        honeypot: '',
    );

    expect($first->status)->toBe(SubmitRegistrationStatus::Registered);

    $tokenTwo = app(BotChallenge::class)->issue($binding);
    $second = $action->execute(
        fullName: 'Gate Dos',
        email: 'GATE-DUPLICATE@example.com',
        phone: '+34600000011',
        photoVideoConsent: false,
        newsletterOptIn: true,
        ipAddress: '198.51.100.11',
        formChallengeToken: $tokenTwo,
        sessionBinding: $binding,
        honeypot: '',
    );

    expect($second->status)->toBe(SubmitRegistrationStatus::AlreadyRegistered)
        ->and(EventRegistration::query()->where('event_key', 'talenton-2026-final')->count())->toBe(1);
});
