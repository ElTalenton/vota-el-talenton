<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $slug
 * @property string $team_name
 * @property string $project_name
 * @property string $island
 * @property string $summary
 * @property string $description
 * @property int $display_order
 * @property string $media_state
 * @property string|null $logo_path
 * @property string|null $image_path
 * @property string|null $video_url
 * @property string|null $video_title
 * @property string|null $external_url
 * @property string|null $external_url_label
 * @property bool $is_fictitious
 * @property bool $is_published
 */
#[Fillable([
    'slug',
    'team_name',
    'project_name',
    'island',
    'summary',
    'description',
    'display_order',
    'media_state',
    'logo_path',
    'image_path',
    'video_url',
    'video_title',
    'external_url',
    'external_url_label',
    'is_fictitious',
    'is_published',
])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    /**
     * @return HasMany<ProjectMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    /**
     * @param  Builder<Project>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('is_published', true);
    }

    /**
     * @param  Builder<Project>  $query
     */
    public function scopeOrderedForDisplay(Builder $query): void
    {
        $query->orderBy('display_order');
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
            'is_fictitious' => 'boolean',
            'is_published' => 'boolean',
        ];
    }
}
