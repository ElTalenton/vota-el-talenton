<?php

namespace App\Models;

use App\Voting\Window\UtcImmutableDateTime;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property string $event_key
 * @property Carbon|null $opens_at
 * @property Carbon|null $closes_at
 * @property string $timezone
 */
#[Fillable(['event_key', 'opens_at', 'closes_at', 'timezone'])]
class VotingWindow extends Model
{
    protected static function booted(): void
    {
        static::updating(function (VotingWindow $window): void {
            if ($window->isDirty('event_key')) {
                throw new LogicException('The voting window event key is immutable.');
            }
        });
    }

    /**
     * @return HasMany<VoteVerification, $this>
     */
    public function verifications(): HasMany
    {
        return $this->hasMany(VoteVerification::class);
    }

    /**
     * @return HasMany<Vote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class);
    }

    /**
     * @return HasMany<SecurityEvent, $this>
     */
    public function securityEvents(): HasMany
    {
        return $this->hasMany(SecurityEvent::class);
    }

    /** @return HasOne<PopularVoteResult, $this> */
    public function popularVoteResult(): HasOne
    {
        return $this->hasOne(PopularVoteResult::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opens_at' => UtcImmutableDateTime::class,
            'closes_at' => UtcImmutableDateTime::class,
        ];
    }
}
