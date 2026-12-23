<?php

use App\Mail\EventRegistrationConfirmation;
use App\Models\EventRegistration;
use App\Registration\SendEventRegistrationConfirmationEmail;
use App\Voting\Verification\VerificationMailerPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
        'voting.delivery.mailer' => 'verification',
        'voting.delivery.claim_ttl_seconds' => 60,
        'voting.delivery.job_timeout_seconds' => 15,
        'voting.delivery.claim_safety_margin_seconds' => 1,
        'mail.mailers.verification' => ['transport' => 'smtp', 'timeout' => 15],
        'queue.default' => 'database',
        'registration.event.key' => 'talenton-2026-final',
    ]);
    CarbonImmutable::setTestNow('2026-09-10 10:30:00 UTC');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    app()->instance('env', 'testing');
});

it('renders the confirmed reservation and complete event programme', function () {
    $mail = new EventRegistrationConfirmation;
    $html = $mail->render();

    expect($mail)->not->toBeInstanceOf(ShouldQueue::class)
        ->and($mail->envelope()->subject)->toBe('Tu plaza está confirmada · El Talentón Junior 2026')
        ->and($html)->toContain('Tu plaza está confirmada')
        ->toContain('Sábado, 12 de septiembre de 2026')
        ->toContain('Teatro Circo de Marte')
        ->toContain('Santa Cruz de La Palma')
        ->toContain('16:45 h')
        ->toContain('Apertura de puertas')
        ->toContain('17:00 h')
        ->toContain('Apertura institucional')
        ->toContain('17:25 h')
        ->toContain('Conexión con China')
        ->toContain('17:35 h')
        ->toContain('Presentación de los proyectos finalistas')
        ->toContain('19:00 h')
        ->toContain('Show especial de Adri y Rod')
        ->toContain('19:45 h')
        ->toContain('Entrega de premios y clausura')
        ->toContain('20:00 h')
        ->toContain('Final de fiesta en la Plaza de Santo Domingo')
        ->toContain('hasta las 23:00 horas')
        ->toContain('DJs, food trucks')
        ->not->toContain('newsletter');
});

it('uses an encrypted unique after-commit job on the worker default queue', function () {
    $job = new SendEventRegistrationConfirmationEmail(42);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->queue)->toBe('default')
        ->and($job->afterCommit)->toBeTrue()
        ->and($job->tries)->toBe(3)
        ->and($job->uniqueId())->toBe('event-registration-confirmation:42');
});

it('sends through the safe smtp mailer and persists delivery once', function () {
    app()->instance('env', 'production');
    Mail::fake();
    $registration = EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'email' => 'attendee@example.test',
        'confirmation_email_sent_at' => null,
    ]);
    $job = new SendEventRegistrationConfirmationEmail($registration->id);

    $job->handle(app(VerificationMailerPolicy::class));
    $firstSentAt = $registration->fresh()->confirmation_email_sent_at;
    $job->handle(app(VerificationMailerPolicy::class));

    Mail::assertSent(EventRegistrationConfirmation::class, fn (EventRegistrationConfirmation $mail): bool => $mail->hasTo('attendee@example.test'));
    Mail::assertSent(EventRegistrationConfirmation::class, 1);
    expect($firstSentAt)->toEqual(CarbonImmutable::now('UTC'))
        ->and($registration->fresh()->confirmation_email_sent_at)->toEqual($firstSentAt);
});

it('queues only unsent registrations for the configured event when explicitly executed', function () {
    Queue::fake();
    $pending = EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'confirmation_email_sent_at' => null,
    ]);
    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'confirmation_email_sent_at' => CarbonImmutable::now('UTC')->subHour(),
    ]);
    EventRegistration::factory()->create([
        'event_key' => 'otro-evento',
        'confirmation_email_sent_at' => null,
    ]);

    $this->artisan('registrations:send-confirmations')
        ->expectsOutputToContain('1 confirmación pendiente')
        ->assertSuccessful();
    Queue::assertNothingPushed();

    $this->artisan('registrations:send-confirmations', ['--execute' => true])
        ->expectsOutputToContain('1 confirmación encolada')
        ->assertSuccessful();
    Queue::assertPushedOn('default', SendEventRegistrationConfirmationEmail::class, fn (SendEventRegistrationConfirmationEmail $job): bool => $job->registrationId === $pending->id);
    Queue::assertPushed(SendEventRegistrationConfirmationEmail::class, 1);
});
