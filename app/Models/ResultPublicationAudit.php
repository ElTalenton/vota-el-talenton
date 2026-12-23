<?php

namespace App\Models;

use App\Voting\Window\UtcImmutableDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int|null $popular_vote_result_id
 * @property int|null $final_event_result_id
 * @property string $action
 * @property int $actor_user_id
 * @property CarbonImmutable $occurred_at
 */
#[Fillable([
    'popular_vote_result_id',
    'final_event_result_id',
    'action',
    'actor_user_id',
    'occurred_at',
])]
class ResultPublicationAudit extends Model
{
    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('A result publication audit is immutable.');
        });

        static::deleting(function (): void {
            throw new LogicException('A result publication audit cannot be deleted.');
        });
    }

    /** @return BelongsTo<PopularVoteResult, $this> */
    public function popularVoteResult(): BelongsTo
    {
        return $this->belongsTo(PopularVoteResult::class);
    }

    /** @return BelongsTo<FinalEventResult, $this> */
    public function finalEventResult(): BelongsTo
    {
        return $this->belongsTo(FinalEventResult::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => UtcImmutableDateTime::class];
    }
}
