<?php

namespace App\Models;

use App\Enums\SecurityEventType;
use App\Voting\Window\UtcImmutableDateTime;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $voting_window_id
 * @property int|null $actor_user_id
 * @property SecurityEventType $event_type
 * @property string|null $verification_public_id
 * @property string|null $email_hash
 * @property string|null $ip_hash
 * @property array<string, mixed>|null $metadata
 */
#[Fillable([
    'voting_window_id',
    'actor_user_id',
    'event_type',
    'verification_public_id',
    'email_hash',
    'ip_hash',
    'metadata',
])]
#[Hidden(['actor_user_id', 'verification_public_id', 'email_hash', 'ip_hash'])]
class SecurityEvent extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<VotingWindow, $this>
     */
    public function votingWindow(): BelongsTo
    {
        return $this->belongsTo(VotingWindow::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_type' => SecurityEventType::class,
            'metadata' => 'array',
            'created_at' => UtcImmutableDateTime::class,
        ];
    }
}
