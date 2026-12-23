<?php

namespace App\Voting\Results;

use App\Models\Project;
use App\Support\PublicMediaUrl;

final class BuildBetaResultPreview
{
    /** @var list<int> */
    private const SHARES = [597, 166, 59, 58, 43, 34, 20, 17, 6];

    /** @var list<string> */
    private const APPROVED_DEMO_ORDER = [
        'tenerife-pyroscan',
        'repesca-gran-canaria-latido',
        'lanzarote-islas-infinitas',
        'el-hierro-mi-campo',
        'fuerteventura-alisiomed',
        'la-gomera-alisios',
        'la-graciosa-viva',
        'gran-canaria-ruta-sonora',
        'la-palma-octava-modular',
    ];

    public function execute(): PublicResultProjection
    {
        $projects = Project::query()->published()->orderedForDisplay()->get()
            ->sortBy(function (Project $project): int {
                $position = array_search($project->slug, self::APPROVED_DEMO_ORDER, true);

                return $position === false ? 1000 + $project->display_order : $position;
            })
            ->values();

        if ($projects->isEmpty()) {
            return new PublicResultProjection(null, null, isPreview: true);
        }

        $entries = [];

        foreach ($projects as $index => $project) {
            $entries[] = new PublicPopularResultEntry(
                position: $index + 1,
                projectId: $project->id,
                slug: $project->slug,
                projectName: $project->project_name,
                teamName: $project->team_name,
                island: $project->island,
                imageUrl: PublicMediaUrl::resolve($project->image_path),
                shareTenths: self::SHARES[$index] ?? 0,
                isWinner: $index === 0,
            );
        }

        $popularWinner = $this->winner($projects->first());
        $finalWinner = $this->winner($projects->get(2) ?? $projects->first());

        return new PublicResultProjection(
            popularWinner: $popularWinner,
            finalWinner: $finalWinner,
            popularEntries: $entries,
            popularWinnerScoreHundredths: 3000,
            isPreview: true,
        );
    }

    private function winner(Project $project): PublicResultWinner
    {
        return new PublicResultWinner(
            projectId: $project->id,
            slug: $project->slug,
            projectName: $project->project_name,
            teamName: $project->team_name,
            island: $project->island,
            imageUrl: PublicMediaUrl::resolve($project->image_path),
        );
    }
}
