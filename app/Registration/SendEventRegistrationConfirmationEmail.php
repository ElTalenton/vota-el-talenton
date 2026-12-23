<?php

namespace App\Registration;

use App\Mail\EventRegistrationConfirmation;
use App\Models\EventRegistration;
use App\Voting\Verification\VerificationMailerPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

final class SendEventRegistrationConfirmationEmail implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public int $timeout = 30;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $registrationId)
    {
        $this->onQueue('default');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'event-registration-confirmation:'.$this->registrationId;
    }

    public function handle(VerificationMailerPolicy $policy): void
    {
        if (! Schema::hasColumn('event_registrations', 'confirmation_email_sent_at')) {
            throw new RuntimeException('Registration confirmation delivery is unavailable.');
        }

        $lock = Cache::lock('registration:confirmation-delivery:'.$this->registrationId, 45);

        if (! $lock->get()) {
            throw new RuntimeException('Registration confirmation delivery is temporarily unavailable.');
        }

        try {
            $registration = EventRegistration::query()
                ->whereKey($this->registrationId)
                ->where('event_key', (string) config('registration.event.key'))
                ->first(['id', 'email', 'confirmation_email_sent_at']);

            if (! $registration instanceof EventRegistration || $registration->confirmation_email_sent_at !== null) {
                return;
            }

            try {
                Mail::mailer($policy->assertSafe())
                    ->to($registration->email)
                    ->send(new EventRegistrationConfirmation);
            } catch (Throwable) {
                throw new RuntimeException('Registration confirmation delivery failed.');
            }

            EventRegistration::query()
                ->whereKey($registration->id)
                ->whereNull('confirmation_email_sent_at')
                ->update(['confirmation_email_sent_at' => CarbonImmutable::now('UTC')]);
        } finally {
            $lock->release();
        }
    }
}
