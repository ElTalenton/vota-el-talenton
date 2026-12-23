<?php

namespace App\Console\Commands;

use App\Models\EventRegistration;
use App\Registration\SendEventRegistrationConfirmationEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class SendEventRegistrationConfirmations extends Command
{
    protected $signature = 'registrations:send-confirmations {--execute : Enqueue every unsent confirmation for the configured event}';

    protected $description = 'Safely enqueue missing attendance confirmation emails for the configured event.';

    public function handle(): int
    {
        if (! Schema::hasColumn('event_registrations', 'confirmation_email_sent_at')) {
            $this->error('La migración de confirmaciones todavía no está aplicada.');

            return self::FAILURE;
        }

        $eventKey = (string) config('registration.event.key');
        $query = EventRegistration::query()
            ->where('event_key', $eventKey)
            ->whereNull('confirmation_email_sent_at');
        $pending = (clone $query)->count();

        if (! $this->option('execute')) {
            $this->info($pending.' '.($pending === 1 ? 'confirmación pendiente' : 'confirmaciones pendientes').'.');

            return self::SUCCESS;
        }

        $queued = 0;
        $query->select(['id'])->orderBy('id')->chunkById(100, function ($registrations) use (&$queued): void {
            foreach ($registrations as $registration) {
                SendEventRegistrationConfirmationEmail::dispatch($registration->id);
                $queued++;
            }
        });

        $this->info($queued.' '.($queued === 1 ? 'confirmación encolada' : 'confirmaciones encoladas').'.');

        return self::SUCCESS;
    }
}
