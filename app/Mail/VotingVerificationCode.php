<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class VotingVerificationCode extends Mailable
{
    public function __construct(
        public readonly string $code,
        public readonly int $expiresInMinutes,
        public readonly bool $isBeta = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: ($this->isBeta ? '[BETA] ' : '').'Tu código para votar en El Talentón 2026',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.voting-verification-code',
            with: ['isBeta' => $this->isBeta],
        );
    }
}
