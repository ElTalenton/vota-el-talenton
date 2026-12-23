<?php

namespace App\Models;

use App\Voting\Window\UtcImmutableDateTime;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $voting_window_id
 * @property string $public_id
 * @property string $email_hash
 * @property string|null $email_encrypted
 * @property string|null $flow_token_hash
 * @property string|null $code_hash
 * @property string|null $ip_hash
 * @property Carbon $expires_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $used_at
 * @property int $attempt_count
 * @property int $resend_count
 * @property int $code_generation
 * @property int|null $active_slot
 * @property string|null $delivery_claim_token
 * @property Carbon|null $delivery_claimed_at
 * @property Carbon $last_sent_at
 */
#[Fillable([
    'public_id',
    'voting_window_id',
    'email_hash',
    'email_encrypted',
    'flow_token_hash',
    'code_hash',
    'ip_hash',
    'expires_at',
    'verified_at',
    'used_at',
    'attempt_count',
    'resend_count',
    'code_generation',
    'active_slot',
    'delivery_claim_token',
    'delivery_claimed_at',
    'last_sent_at',
])]
#[Hidden([
    'email_hash',
    'email_encrypted',
    'flow_token_hash',
    'code_hash',
    'ip_hash',
    'delivery_claim_token',
    'delivery_claimed_at',
])]
class VoteVerification extends Model
{
    /**
     * @return BelongsTo<VotingWindow, $this>
     */
    public function votingWindow(): BelongsTo
    {
        return $this->belongsTo(VotingWindow::class);
    }

    /**
     * @return HasOne<Vote, $this>
     */
    public function vote(): HasOne
    {
        return $this->hasOne(Vote::class, 'verification_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_encrypted' => 'encrypted',
            'expires_at' => UtcImmutableDateTime::class,
            'verified_at' => UtcImmutableDateTime::class,
            'used_at' => UtcImmutableDateTime::class,
            'attempt_count' => 'integer',
            'resend_count' => 'integer',
            'code_generation' => 'integer',
            'active_slot' => 'integer',
            'delivery_claimed_at' => UtcImmutableDateTime::class,
            'last_sent_at' => UtcImmutableDateTime::class,
        ];
    }
}
