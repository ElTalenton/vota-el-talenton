<?php

namespace App\Models;

use App\Enums\PopularVoteResultStatus;
use App\Voting\Window\UtcImmutableDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property int $id
 * @property int $voting_window_id
 * @property PopularVoteResultStatus $status
 * @property int|null $winner_project_id
 * @property int $total_valid_votes
 * @property CarbonImmutable $window_closed_at
 * @property CarbonImmutable $computed_at
 * @property int $computed_by_user_id
 * @property bool $is_published
 * @property CarbonImmutable|null $published_at
 * @property int|null $published_by_user_id
 * @property CarbonImmutable|null $unpublished_at
 * @property int|null $unpublished_by_user_id
 */
#[Fillable([
    'voting_window_id',
    'status',
    'winner_project_id',
    'total_valid_votes',
    'window_closed_at',
    'computed_at',
    'computed_by_user_id',
    'is_published',
    'published_at',
    'published_by_user_id',
    'unpublished_at',
    'unpublished_by_user_id',
])]
class PopularVoteResult extends Model
{
    protected static function booted(): void
    {
        static::updating(function (PopularVoteResult $result): void {
            $allowed = [
                'is_published',
                'published_at',
                'published_by_user_id',
                'unpublished_at',
                'unpublished_by_user_id',
                'updated_at',
            ];

            if (array_diff(array_keys($result->getDirty()), $allowed) !== []) {
                throw new LogicException('A calculated popular vote result is immutable.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('A calculated popular vote result cannot be deleted.');
        });
    }

    /** @return BelongsTo<VotingWindow, $this> */
    public function votingWindow(): BelongsTo
    {
        return $this->belongsTo(VotingWindow::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function winnerProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'winner_project_id');
    }

    /** @return BelongsTo<User, $this> */
    public function computedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'computed_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function unpublishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unpublished_by_user_id');
    }

    /** @return HasMany<PopularVoteResultEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(PopularVoteResultEntry::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => PopularVoteResultStatus::class,
            'total_valid_votes' => 'integer',
            'window_closed_at' => UtcImmutableDateTime::class,
            'computed_at' => UtcImmutableDateTime::class,
            'is_published' => 'boolean',
            'published_at' => UtcImmutableDateTime::class,
            'unpublished_at' => UtcImmutableDateTime::class,
        ];
    }
}
