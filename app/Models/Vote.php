<?php

namespace App\Models;

use App\Voting\Window\UtcImmutableDateTime;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $voting_window_id
 * @property int $project_id
 * @property string $voter_identity_hash
 * @property int $verification_id
 */
#[Fillable([
    'voting_window_id',
    'project_id',
    'voter_identity_hash',
    'verification_id',
])]
#[Hidden(['voter_identity_hash'])]
class Vote extends Model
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
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<VoteVerification, $this>
     */
    public function verification(): BelongsTo
    {
        return $this->belongsTo(VoteVerification::class, 'verification_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => UtcImmutableDateTime::class,
        ];
    }
}
