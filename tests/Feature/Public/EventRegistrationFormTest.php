<?php

use App\Livewire\EventRegistrationForm;
use App\Models\EventRegistration;
use App\Registration\SubmitEventRegistration;
use App\Voting\Antibot\BotChallenge;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('e', 32)),
        'registration.identity_key' => 'registration-form-test-key',
        'registration.event.key' => 'talenton-2026-final',
        'registration.rate_limits.submit_email' => ['max_attempts' => 50, 'decay_minutes' => 15],
        'registration.rate_limits.submit_ip' => ['max_attempts' => 50, 'decay_minutes' => 15],
        'voting.antibot.min_age_seconds' => 0,
        'voting.antibot.max_age_minutes' => 30,
    ]);
    Cache::flush();
    Queue::fake();
});

function validRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'fullName' => 'Ana López',
        'email' => 'ana@example.com',
        'phone' => '+34600123456',
        'photoVideoConsent' => 'si',
        'newsletterOptIn' => 'no',
    ], $overrides);
}

it('rejects a stale registration form and a domain submission after the archive closes', function () {
    $payload = validRegistrationPayload();
    $component = Livewire::test(EventRegistrationForm::class)
        ->set('fullName', $payload['fullName'])
        ->set('email', $payload['email'])
        ->set('phone', $payload['phone'])
        ->set('photoVideoConsent', $payload['photoVideoConsent'])
        ->set('newsletterOptIn', $payload['newsletterOptIn']);

    $action = app(SubmitEventRegistration::class);
    $binding = 'archive-registration-test';
    $challenge = app(BotChallenge::class)->issue($binding);
    config(['app.vota_archive_closed' => true]);

    $component->call('submit')->assertForbidden();
    $result = $action->execute(
        fullName: $payload['fullName'],
        email: $payload['email'],
        phone: $payload['phone'],
        photoVideoConsent: true,
        newsletterOptIn: false,
        ipAddress: '192.0.2.1',
        formChallengeToken: $challenge,
        sessionBinding: $binding,
        honeypot: '',
    );

    expect($result->status->value)->toBe('closed')
        ->and(EventRegistration::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('registers an attendee and shows the confirmation panel', function () {
    $payload = validRegistrationPayload();

    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', $payload['fullName'])
        ->set('email', $payload['email'])
        ->set('phone', $payload['phone'])
        ->set('photoVideoConsent', $payload['photoVideoConsent'])
        ->set('newsletterOptIn', $payload['newsletterOptIn'])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('registered', true)
        ->assertSee('También recibirás por correo la confirmación con el lugar, los horarios y el programa completo.');

    expect(EventRegistration::query()->count())->toBe(1);
});

it('requires the full name', function () {
    Livewire::test(EventRegistrationForm::class)
        ->set('email', 'ana@example.com')
        ->set('phone', '+34600123456')
        ->set('photoVideoConsent', 'si')
        ->set('newsletterOptIn', 'no')
        ->call('submit')
        ->assertHasErrors(['fullName' => 'required']);
});

it('rejects a whitespace-only full name and phone as if they were empty', function () {
    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', '    ')
        ->set('email', 'ana@example.com')
        ->set('phone', '   ')
        ->set('photoVideoConsent', 'si')
        ->set('newsletterOptIn', 'no')
        ->call('submit')
        ->assertHasErrors(['fullName' => 'required', 'phone' => 'required']);

    expect(EventRegistration::query()->count())->toBe(0);
});

it('rejects an invalid email format', function () {
    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', 'Ana López')
        ->set('email', 'not-an-email')
        ->set('phone', '+34600123456')
        ->set('photoVideoConsent', 'si')
        ->set('newsletterOptIn', 'no')
        ->call('submit')
        ->assertHasErrors(['email']);
});

it('requires the phone number', function () {
    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', 'Ana López')
        ->set('email', 'ana@example.com')
        ->set('photoVideoConsent', 'si')
        ->set('newsletterOptIn', 'no')
        ->call('submit')
        ->assertHasErrors(['phone' => 'required']);
});

it('accepts either answer for photo/video consent as long as it is answered', function (string $answer) {
    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', 'Ana López')
        ->set('email', 'ana-'.$answer.'@example.com')
        ->set('phone', '+34600123456')
        ->set('photoVideoConsent', $answer)
        ->set('newsletterOptIn', 'no')
        ->call('submit')
        ->assertHasNoErrors();
})->with(['si', 'no']);

it('accepts either answer for the newsletter opt-in as long as it is answered', function (string $answer) {
    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', 'Ana López')
        ->set('email', 'ana-newsletter-'.$answer.'@example.com')
        ->set('phone', '+34600123456')
        ->set('photoVideoConsent', 'si')
        ->set('newsletterOptIn', $answer)
        ->call('submit')
        ->assertHasNoErrors();
})->with(['si', 'no']);

it('requires an explicit answer for both consent questions', function () {
    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', 'Ana López')
        ->set('email', 'ana@example.com')
        ->set('phone', '+34600123456')
        ->call('submit')
        ->assertHasErrors(['photoVideoConsent' => 'required', 'newsletterOptIn' => 'required']);
});

it('rejects a submission caught by the honeypot', function () {
    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', 'Bot Bot')
        ->set('email', 'bot@example.com')
        ->set('phone', '+34600123456')
        ->set('photoVideoConsent', 'si')
        ->set('newsletterOptIn', 'no')
        ->set('website', 'https://spam.example')
        ->call('submit');

    expect(EventRegistration::query()->count())->toBe(0);
});

it('treats a resubmission of an already-registered email as a friendly confirmation', function () {
    $payload = validRegistrationPayload(['email' => 'ya-registrado@example.com']);

    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', $payload['fullName'])
        ->set('email', $payload['email'])
        ->set('phone', $payload['phone'])
        ->set('photoVideoConsent', $payload['photoVideoConsent'])
        ->set('newsletterOptIn', $payload['newsletterOptIn'])
        ->call('submit');

    Livewire::test(EventRegistrationForm::class)
        ->set('fullName', $payload['fullName'])
        ->set('email', $payload['email'])
        ->set('phone', $payload['phone'])
        ->set('photoVideoConsent', $payload['photoVideoConsent'])
        ->set('newsletterOptIn', $payload['newsletterOptIn'])
        ->call('submit')
        ->assertSet('registered', true);

    expect(EventRegistration::query()->count())->toBe(1);
});

it('ignores a second in-flight submit call once the first has already registered the attendee', function () {
    $payload = validRegistrationPayload();

    $component = Livewire::test(EventRegistrationForm::class)
        ->set('fullName', $payload['fullName'])
        ->set('email', $payload['email'])
        ->set('phone', $payload['phone'])
        ->set('photoVideoConsent', $payload['photoVideoConsent'])
        ->set('newsletterOptIn', $payload['newsletterOptIn'])
        ->call('submit')
        ->assertSet('registered', true);

    // Simulate a double-submit (e.g. a duplicate click) firing again on the
    // already-registered component instance.
    $component->call('submit');

    expect(EventRegistration::query()->count())->toBe(1);
});
