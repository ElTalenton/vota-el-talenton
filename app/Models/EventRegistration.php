<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EventRegistrationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $event_key
 * @property string $full_name
 * @property string $email
 * @property string $phone
 * @property string $email_identity_hash
 * @property bool $photo_video_consent
 * @property bool $newsletter_opt_in
 * @property CarbonImmutable|null $confirmation_email_sent_at
 */
#[Fillable([
    'event_key',
    'full_name',
    'email',
    'phone',
    'email_identity_hash',
    'photo_video_consent',
    'newsletter_opt_in',
])]
class EventRegistration extends Model
{
    /** @use HasFactory<EventRegistrationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'photo_video_consent' => 'boolean',
            'newsletter_opt_in' => 'boolean',
            'confirmation_email_sent_at' => 'immutable_datetime',
        ];
    }
}
