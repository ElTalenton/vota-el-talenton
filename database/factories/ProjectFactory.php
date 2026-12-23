<?php

namespace Database\Factories;

use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'slug' => fake()->unique()->slug(3),
            'team_name' => '[EQUIPO FICTICIO]',
            'project_name' => '[PROYECTO FICTICIO]',
            'island' => '[ISLA FICTICIA]',
            'summary' => '[DESCRIPCIÓN FICTICIA DE PRUEBA.]',
            'description' => '[DESCRIPCIÓN FICTICIA AMPLIADA DE PRUEBA.]',
            'display_order' => fake()->unique()->numberBetween(10, 9999),
            'media_state' => 'none',
            'logo_path' => null,
            'image_path' => null,
            'video_url' => null,
            'video_title' => null,
            'is_fictitious' => true,
            'is_published' => true,
        ];
    }
}
