<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class EventRegistrationConfirmation extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Tu plaza está confirmada · El Talentón Junior 2026',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.event-registration-confirmation',
            text: 'mail.event-registration-confirmation-text',
        );
    }
}
