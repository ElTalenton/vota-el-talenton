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
 * @property string $event_key
 * @property int $winner_project_id
 * @property int|null $popular_vote_result_id
 * @property string $project_name_snapshot
 * @property string $team_name_snapshot
 * @property string $island_snapshot
 * @property string $slug_snapshot
 * @property CarbonImmutable $announced_at
 * @property bool $is_published
 * @property CarbonImmutable|null $published_at
 * @property int|null $published_by_user_id
 * @property CarbonImmutable|null $unpublished_at
 * @property int|null $unpublished_by_user_id
 */
#[Fillable([
    'event_key',
    'winner_project_id',
    'popular_vote_result_id',
    'project_name_snapshot',
    'team_name_snapshot',
    'island_snapshot',
    'slug_snapshot',
    'announced_at',
    'is_published',
    'published_at',
    'published_by_user_id',
    'unpublished_at',
    'unpublished_by_user_id',
])]
class FinalEventResult extends Model
{
    protected static function booted(): void
    {
        static::updating(function (FinalEventResult $result): void {
            $allowed = [
                'is_published',
                'published_at',
                'published_by_user_id',
                'unpublished_at',
                'unpublished_by_user_id',
                'updated_at',
            ];

            if (array_diff(array_keys($result->getDirty()), $allowed) !== []) {
                throw new LogicException('A final event result is immutable.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('A final event result cannot be deleted.');
        });
    }

    /** @return BelongsTo<Project, $this> */
    public function winnerProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'winner_project_id');
    }

    /** @return BelongsTo<PopularVoteResult, $this> */
    public function popularVoteResult(): BelongsTo
    {
        return $this->belongsTo(PopularVoteResult::class);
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'announced_at' => UtcImmutableDateTime::class,
            'is_published' => 'boolean',
            'published_at' => UtcImmutableDateTime::class,
            'unpublished_at' => UtcImmutableDateTime::class,
        ];
    }
}
