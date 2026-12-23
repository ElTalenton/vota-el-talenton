<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int $popular_vote_result_id
 * @property int $project_id
 * @property int $vote_count
 * @property string $project_name_snapshot
 * @property string $team_name_snapshot
 * @property string $island_snapshot
 * @property string $slug_snapshot
 */
#[Fillable([
    'popular_vote_result_id',
    'project_id',
    'vote_count',
    'project_name_snapshot',
    'team_name_snapshot',
    'island_snapshot',
    'slug_snapshot',
])]
class PopularVoteResultEntry extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Popular vote result entries are immutable.');
        });

        static::deleting(function (): void {
            throw new LogicException('Popular vote result entries cannot be deleted.');
        });
    }

    /** @return BelongsTo<PopularVoteResult, $this> */
    public function popularVoteResult(): BelongsTo
    {
        return $this->belongsTo(PopularVoteResult::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['vote_count' => 'integer'];
    }
}
