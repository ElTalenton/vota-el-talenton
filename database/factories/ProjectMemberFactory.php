<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectMember;
use ArrayObject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectMember>
 */
class ProjectMemberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => '[INTEGRANTE FICTICIO]',
        ];
    }

    public function configure(): static
    {
        /** @var ArrayObject<int, int> $positionsByProject */
        $positionsByProject = new ArrayObject;

        return $this->state(
            function (array $attributes) use ($positionsByProject): array {
                return [
                    'position' => function (array $attributes) use ($positionsByProject): int {
                        $projectId = $attributes['project_id'];

                        if (! $positionsByProject->offsetExists($projectId)) {
                            $positionsByProject[$projectId] = ProjectMember::query()
                                ->where('project_id', $projectId)
                                ->max('position') ?? 0;
                        }

                        return ++$positionsByProject[$projectId];
                    },
                ];
            },
        );
    }
}
