<?php

namespace App\Registration;

use App\Models\EventRegistration;
use App\Registration\Identity\RegistrationIdentityHasher;
use App\Registration\RateLimit\RegistrationRateLimiter;
use App\Voting\Antibot\BotChallenge;
use App\Voting\Identity\EmailNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

final readonly class SubmitEventRegistration
{
    public function __construct(
        private BotChallenge $botChallenge,
        private EmailNormalizer $emailNormalizer,
        private RegistrationIdentityHasher $hasher,
        private RegistrationRateLimiter $rateLimiter,
    ) {}

    public function execute(
        string $fullName,
        string $email,
        string $phone,
        bool $photoVideoConsent,
        bool $newsletterOptIn,
        string $ipAddress,
        string $formChallengeToken,
        string $sessionBinding,
        string $honeypot,
    ): SubmitRegistrationResult {
        if (config('app.vota_archive_closed') || config('app.vota_results_read_only')) {
            return new SubmitRegistrationResult(SubmitRegistrationStatus::Closed);
        }

        if (! $this->botChallenge->passes($formChallengeToken, $sessionBinding, $honeypot)) {
            return new SubmitRegistrationResult(SubmitRegistrationStatus::BotRejected);
        }

        try {
            $normalizedEmail = $this->emailNormalizer->normalize($email);
        } catch (InvalidArgumentException) {
            return new SubmitRegistrationResult(SubmitRegistrationStatus::InvalidEmail);
        }

        $rateLimit = $this->rateLimiter->consume($normalizedEmail, $ipAddress);

        if (! $rateLimit->allowed) {
            return new SubmitRegistrationResult(SubmitRegistrationStatus::RateLimited, $rateLimit->retryAfterSeconds);
        }

        $eventKey = (string) config('registration.event.key');
        $identityHash = $this->hasher->hash($normalizedEmail);

        try {
            $registration = EventRegistration::query()->create([
                'event_key' => $eventKey,
                'full_name' => trim($fullName),
                'email' => $normalizedEmail,
                'phone' => trim($phone),
                'email_identity_hash' => $identityHash,
                'photo_video_consent' => $photoVideoConsent,
                'newsletter_opt_in' => $newsletterOptIn,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isExpectedRegistrationConstraint($exception)) {
                throw $exception;
            }

            $this->queueMissingConfirmationForIdentity($eventKey, $identityHash);

            return new SubmitRegistrationResult(SubmitRegistrationStatus::AlreadyRegistered);
        }

        $this->queueConfirmation($registration);

        return new SubmitRegistrationResult(SubmitRegistrationStatus::Registered);
    }

    private function queueMissingConfirmationForIdentity(string $eventKey, string $identityHash): void
    {
        if (! Schema::hasColumn('event_registrations', 'confirmation_email_sent_at')) {
            return;
        }

        $registration = EventRegistration::query()
            ->where('event_key', $eventKey)
            ->where('email_identity_hash', $identityHash)
            ->first(['id', 'confirmation_email_sent_at']);

        if ($registration instanceof EventRegistration) {
            $this->queueConfirmation($registration);
        }
    }

    private function queueConfirmation(EventRegistration $registration): void
    {
        if (
            ! Schema::hasColumn('event_registrations', 'confirmation_email_sent_at')
            || $registration->confirmation_email_sent_at !== null
        ) {
            return;
        }

        try {
            SendEventRegistrationConfirmationEmail::dispatch($registration->id);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function isExpectedRegistrationConstraint(UniqueConstraintViolationException $exception): bool
    {
        if ($exception->index === 'event_registrations_event_identity_unique') {
            return true;
        }

        $columns = $exception->columns;
        sort($columns);

        return $columns === ['email_identity_hash', 'event_key'];
    }
}
