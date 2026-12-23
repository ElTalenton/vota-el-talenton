<?php

use App\Models\EventRegistration;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Registration\SendEventRegistrationConfirmationEmail;
use App\Registration\SubmitEventRegistration;
use App\Registration\SubmitRegistrationStatus;
use App\Voting\Antibot\BotChallenge;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('r', 32)),
        'registration.identity_key' => 'registration-test-key',
        'registration.event.key' => 'talenton-2026-final',
        'registration.rate_limits.submit_email' => ['max_attempts' => 3, 'decay_minutes' => 15],
        'registration.rate_limits.submit_ip' => ['max_attempts' => 10, 'decay_minutes' => 15],
    ]);
    Cache::flush();
    Queue::fake();
});

function registrationChallenge(): array
{
    $binding = 'session-binding-under-test';
    $token = app(BotChallenge::class)->issue($binding);
    test()->travel(5)->seconds();

    return [$token, $binding];
}

it('registers a valid attendee', function () {
    [$token, $binding] = registrationChallenge();

    $result = app(SubmitEventRegistration::class)->execute(
        fullName: 'María José Pérez',
        email: 'maria@example.com',
        phone: '+34600111222',
        photoVideoConsent: true,
        newsletterOptIn: false,
        ipAddress: '192.0.2.10',
        formChallengeToken: $token,
        sessionBinding: $binding,
        honeypot: '',
    );

    expect($result->status)->toBe(SubmitRegistrationStatus::Registered);

    $registration = EventRegistration::query()->sole();
    expect($registration->event_key)->toBe('talenton-2026-final')
        ->and($registration->full_name)->toBe('María José Pérez')
        ->and($registration->email)->toBe('maria@example.com')
        ->and($registration->phone)->toBe('+34600111222')
        ->and($registration->photo_video_consent)->toBeTrue()
        ->and($registration->newsletter_opt_in)->toBeFalse()
        ->and($registration->email_identity_hash)->not->toBe('')
        ->and($registration->email_identity_hash)->not->toContain('maria');
});

it('queues a confirmation email after a new registration is stored', function () {
    [$token, $binding] = registrationChallenge();

    app(SubmitEventRegistration::class)->execute(
        'Persona Asistente',
        'confirmacion@example.com',
        '+34600111222',
        true,
        false,
        '192.0.2.20',
        $token,
        $binding,
        '',
    );

    $registration = EventRegistration::query()->sole();
    Queue::assertPushedOn('default', SendEventRegistrationConfirmationEmail::class, fn (SendEventRegistrationConfirmationEmail $job): bool => $job->registrationId === $registration->id);
});

it('queues a missing confirmation when an existing attendee submits again', function () {
    [$firstToken, $firstBinding] = registrationChallenge();
    app(SubmitEventRegistration::class)->execute(
        'Persona Asistente',
        'existente@example.com',
        '+34600111222',
        true,
        false,
        '192.0.2.21',
        $firstToken,
        $firstBinding,
        '',
    );
    Queue::fake();

    [$secondToken, $secondBinding] = registrationChallenge();
    app(SubmitEventRegistration::class)->execute(
        'Persona Asistente',
        'existente@example.com',
        '+34600111222',
        true,
        false,
        '192.0.2.22',
        $secondToken,
        $secondBinding,
        '',
    );

    Queue::assertPushed(SendEventRegistrationConfirmationEmail::class, 1);
});

it('does not queue another confirmation after delivery was recorded', function () {
    [$firstToken, $firstBinding] = registrationChallenge();
    app(SubmitEventRegistration::class)->execute(
        'Persona Asistente',
        'confirmada@example.com',
        '+34600111222',
        true,
        false,
        '192.0.2.23',
        $firstToken,
        $firstBinding,
        '',
    );
    EventRegistration::query()->sole()->forceFill(['confirmation_email_sent_at' => now()])->save();
    Queue::fake();

    [$secondToken, $secondBinding] = registrationChallenge();
    app(SubmitEventRegistration::class)->execute(
        'Persona Asistente',
        'confirmada@example.com',
        '+34600111222',
        true,
        false,
        '192.0.2.24',
        $secondToken,
        $secondBinding,
        '',
    );

    Queue::assertNothingPushed();
});

it('normalizes email casing and whitespace before storing', function () {
    [$token, $binding] = registrationChallenge();

    app(SubmitEventRegistration::class)->execute(
        'Nombre Apellido',
        '  MARIA@EXAMPLE.COM  ',
        '+34600111222',
        true,
        true,
        '192.0.2.11',
        $token,
        $binding,
        '',
    );

    expect(EventRegistration::query()->sole()->email)->toBe('maria@example.com');
});

it('rejects an invalid email without creating a row', function () {
    [$token, $binding] = registrationChallenge();

    $result = app(SubmitEventRegistration::class)->execute(
        'Nombre Apellido',
        'not-an-email',
        '+34600111222',
        true,
        true,
        '192.0.2.12',
        $token,
        $binding,
        '',
    );

    expect($result->status)->toBe(SubmitRegistrationStatus::InvalidEmail)
        ->and(EventRegistration::query()->count())->toBe(0);
});

it('treats a resubmission of the same email in the same event as an idempotent duplicate', function () {
    [$tokenA, $bindingA] = registrationChallenge();

    app(SubmitEventRegistration::class)->execute(
        'Primera Vez',
        'duplicado@example.com',
        '+34600111222',
        true,
        true,
        '192.0.2.13',
        $tokenA,
        $bindingA,
        '',
    );

    [$tokenB, $bindingB] = registrationChallenge();

    $result = app(SubmitEventRegistration::class)->execute(
        'Segunda Vez',
        'DUPLICADO@example.com',
        '+34600111333',
        false,
        false,
        '192.0.2.14',
        $tokenB,
        $bindingB,
        '',
    );

    expect($result->status)->toBe(SubmitRegistrationStatus::AlreadyRegistered)
        ->and(EventRegistration::query()->count())->toBe(1);
});

it('rejects a submission that fails the honeypot check', function () {
    [$token, $binding] = registrationChallenge();

    $result = app(SubmitEventRegistration::class)->execute(
        'Bot Bot',
        'bot@example.com',
        '+34600111222',
        true,
        true,
        '192.0.2.15',
        $token,
        $binding,
        'i-am-a-bot',
    );

    expect($result->status)->toBe(SubmitRegistrationStatus::BotRejected)
        ->and(EventRegistration::query()->count())->toBe(0);
});

it('rate limits repeated submissions from the same email', function () {
    config(['registration.rate_limits.submit_email' => ['max_attempts' => 1, 'decay_minutes' => 15]]);

    [$tokenA, $bindingA] = registrationChallenge();
    app(SubmitEventRegistration::class)->execute(
        'Uno',
        'repetido@example.com',
        '+34600111222',
        true,
        true,
        '192.0.2.16',
        $tokenA,
        $bindingA,
        '',
    );

    [$tokenB, $bindingB] = registrationChallenge();
    $result = app(SubmitEventRegistration::class)->execute(
        'Dos',
        'repetido@example.com',
        '+34600111222',
        true,
        true,
        '192.0.2.16',
        $tokenB,
        $bindingB,
        '',
    );

    expect($result->status)->toBe(SubmitRegistrationStatus::RateLimited)
        ->and($result->retryAfterSeconds)->not->toBeNull()
        ->and(EventRegistration::query()->count())->toBe(1);
});

it('keeps registration data out of the votes and vote_verifications tables', function () {
    [$token, $binding] = registrationChallenge();

    app(SubmitEventRegistration::class)->execute(
        'Aislado Aislado',
        'aislado@example.com',
        '+34600111222',
        true,
        true,
        '192.0.2.17',
        $token,
        $binding,
        '',
    );

    expect(Vote::query()->count())->toBe(0)
        ->and(VoteVerification::query()->count())->toBe(0);
});
