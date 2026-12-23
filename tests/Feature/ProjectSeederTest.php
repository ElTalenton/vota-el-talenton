<?php

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ProjectSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

it('stores finalists and their ordered members in the project domain schema', function () {
    expect(Schema::hasTable('projects'))->toBeTrue()
        ->and(Schema::hasTable('project_members'))->toBeTrue();
});

it('seeds exactly nine real finalists', function () {
    $this->seed(ProjectSeeder::class);

    expect(Project::count())->toBe(9)
        ->and(Project::query()->where('is_fictitious', false)->count())->toBe(9);
});

it('seeds unique slugs and display order for every finalist', function () {
    $this->seed(ProjectSeeder::class);

    expect(Project::query()->orderBy('display_order')->pluck('slug')->all())->toBe([
        'gran-canaria-ruta-sonora',
        'la-gomera-alisios',
        'tenerife-pyroscan',
        'fuerteventura-alisiomed',
        'lanzarote-islas-infinitas',
        'la-palma-octava-modular',
        'el-hierro-mi-campo',
        'la-graciosa-viva',
        'repesca-gran-canaria-latido',
    ])
        ->and(Project::query()->pluck('slug')->unique()->count())->toBe(9)
        ->and(Project::query()->pluck('display_order')->unique()->count())->toBe(9);
});

it('renames a finalist whose slug changed instead of leaving the old row as a stale duplicate', function () {
    // Mirrors production's actual pre-release state: the row already exists
    // under the old plural slug from the first content pass.
    $stale = Project::factory()->create([
        'slug' => 'repesca-gran-canaria-latidos',
        'project_name' => 'LATIDOS',
        'team_name' => 'Equipo LATIDOS',
        'display_order' => 9,
    ]);

    $this->seed(ProjectSeeder::class);

    expect(Project::count())->toBe(9)
        ->and(Project::query()->where('slug', 'repesca-gran-canaria-latidos')->exists())->toBeFalse()
        ->and(Project::query()->where('slug', 'repesca-gran-canaria-latido')->value('id'))->toBe($stale->id);
});

it('preserves representative finalist real content', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'tenerife-pyroscan')->firstOrFail();

    expect($project->team_name)->toBe('Equipo PyroScan')
        ->and($project->project_name)->toBe('PyroScan')
        ->and($project->island)->toBe('Tenerife')
        ->and($project->summary)->toBe('Plataforma de prevención y respuesta temprana ante incendios forestales que unifica alertas ciudadanas, administración y empresas para reducir el tiempo de reacción.')
        ->and($project->media_state)->toBe('image')
        ->and($project->logo_path)->toBeNull()
        ->and($project->image_path)->toBe('projects/tenerife-pyroscan.webp')
        ->and($project->video_url)->toBe('https://www.youtube.com/watch?v=DXX1Kjbb2kM')
        ->and($project->video_title)->toBeNull()
        ->and($project->is_fictitious)->toBeFalse();
});

it('preserva los alias ordenados en el caso 76', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'tenerife-pyroscan')->firstOrFail();
    $memberNames = $project->members()->orderBy('position')->pluck('name')->all();

    expect($memberNames)->toContain('Equipo 03 · Integrante 04')
        ->and($memberNames)->not->toContain('Integrante fuera de la demostración 1');
});

it('gives the Repesca Gran Canaria finalist an EQUIPO-prefixed team name distinct from the project name', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'repesca-gran-canaria-latido')->firstOrFail();

    expect($project->team_name)->toBe('EQUIPO LATIDOS')
        ->and($project->project_name)->toBe('LATIDOS')
        ->and($project->slug)->toBe('repesca-gran-canaria-latido')
        ->and(Project::count())->toBe(9);
});

it('renames La Palma to OCTAVA MODULAR under its new slug, preserving the existing row', function () {
    $stale = Project::factory()->create([
        'slug' => 'la-palma-awara',
        'project_name' => 'Awara',
        'team_name' => 'Equipo Awara',
        'display_order' => 6,
    ]);

    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-palma-octava-modular')->firstOrFail();

    expect(Project::count())->toBe(9)
        ->and(Project::query()->where('slug', 'la-palma-awara')->exists())->toBeFalse()
        ->and($project->id)->toBe($stale->id)
        ->and($project->project_name)->toBe('OCTAVA MODULAR')
        ->and($project->team_name)->toBe('EQUIPO OCTAVA MODULAR')
        ->and($project->island)->toBe('La Palma')
        ->and($project->members()->orderBy('position')->pluck('name')->all())->toBe([
            'Equipo 06 · Integrante 01',
            'Equipo 06 · Integrante 02',
            'Equipo 06 · Integrante 03',
            'Equipo 06 · Integrante 04',
        ]);
});

it('updates the Fuerteventura finalist to its final confirmed team', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'fuerteventura-alisiomed')->firstOrFail();

    expect($project->members()->orderBy('position')->pluck('name')->all())->toBe([
        'Equipo 04 · Integrante 01',
        'Equipo 04 · Integrante 02',
        'Equipo 04 · Integrante 03',
    ]);
});

it('updates the El Hierro finalist to its final confirmed team', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'el-hierro-mi-campo')->firstOrFail();

    expect($project->members()->orderBy('position')->pluck('name')->all())->toBe([
        'Equipo 07 · Integrante 01',
        'Equipo 07 · Integrante 02',
        'Equipo 07 · Integrante 03',
    ]);
});

it('adds Equipo 01 · Integrante 04 to the Gran Canaria Ruta Sonora finalist', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'gran-canaria-ruta-sonora')->firstOrFail();

    expect($project->members()->orderBy('position')->pluck('name')->all())->toBe([
        'Equipo 01 · Integrante 01',
        'Equipo 01 · Integrante 02',
        'Equipo 01 · Integrante 03',
        'Equipo 01 · Integrante 04',
    ]);
});

it('renames Ruta Sonora to its official Salitre Records name without changing its slug or team name', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'gran-canaria-ruta-sonora')->firstOrFail();

    expect($project->project_name)->toBe('Ruta Sonora (Salitre Records)')
        ->and($project->team_name)->toBe('Equipo Ruta Sonora')
        ->and($project->slug)->toBe('gran-canaria-ruta-sonora')
        ->and(Project::count())->toBe(9)
        ->and(Project::query()->where('slug', 'gran-canaria-ruta-sonora')->count())->toBe(1);
});

it('gives Ruta Sonora its new Salitre Records cover image under a fresh filename', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'gran-canaria-ruta-sonora')->firstOrFail();

    expect($project->image_path)->toBe('projects/gran-canaria-ruta-sonora-salitre-records.webp')
        ->and(Storage::disk('public')->exists('projects/gran-canaria-ruta-sonora-salitre-records.webp'))->toBeTrue()
        ->and(Storage::disk('public')->exists('projects/gran-canaria-ruta-sonora.webp'))->toBeFalse();
});

it('gives Islas Infinitas its confirmed short summary and final member list', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'lanzarote-islas-infinitas')->firstOrFail();

    expect($project->summary)->toBe('Plataforma que impulsa un turismo sostenible que protege y da valor a lo local')
        ->and($project->members()->orderBy('position')->pluck('name')->all())->toBe([
            'Equipo 05 · Integrante 01',
            'Equipo 05 · Integrante 02',
            'Equipo 05 · Integrante 03',
            'Equipo 05 · Integrante 04',
        ]);
});

it('preserva los alias ordenados en el caso 196', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-graciosa-viva')->firstOrFail();
    $memberNames = $project->members()->orderBy('position')->pluck('name')->all();

    expect($project->summary)->toBe('La Graciosa Viva es una estación turística interactiva y sostenible que muestra la ocupación de las playas y senderos para ayudar a distribuir mejor la afluencia, sin limitar el acceso a nadie.')
        ->and($memberNames)->toContain('Equipo 08 · Integrante 01')
        ->and($memberNames)->not->toContain('Integrante fuera de la demostración 2');
});

it('preserva los alias ordenados en el caso 207', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-graciosa-viva')->firstOrFail();
    $memberNames = $project->members()->orderBy('position')->pluck('name')->all();

    expect($memberNames)->toContain('Equipo 08 · Integrante 03')
        ->and($memberNames)->toContain('Equipo 08 · Integrante 04')
        ->and($memberNames)->not->toContain('Integrante fuera de la demostración 3')
        ->and($memberNames)->not->toContain('Integrante fuera de la demostración 4');
});

it('renames LATIDO to LATIDOS everywhere it appears as the project name, keeping its slug and summary voice', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'repesca-gran-canaria-latido')->firstOrFail();

    expect($project->project_name)->toBe('LATIDOS')
        ->and($project->slug)->toBe('repesca-gran-canaria-latido')
        ->and($project->summary)->toBe('LATIDOS convierte tus paseos por el barrio en descuentos en el comercio local.')
        ->and($project->description)->toContain('dos problemas que LATIDOS conecta con una misma herramienta')
        ->and($project->description)->toContain('con una pulsera LATIDOS, sin necesidad de smartphone')
        ->and($project->description)->not->toContain('Servicio Canario de Salud interesado en fomentar la actividad física')
        ->and($project->description)->toContain('El proyecto combina financiación institucional con una cuota mensual de los comercios adheridos')
        ->and(Project::count())->toBe(9);
});

it('gives LATIDOS its new official cover image under a fresh filename, replacing the old stock photo', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'repesca-gran-canaria-latido')->firstOrFail();

    expect($project->image_path)->toBe('projects/repesca-gran-canaria-latidos-oficial.webp')
        ->and(Storage::disk('public')->exists('projects/repesca-gran-canaria-latidos-oficial.webp'))->toBeTrue()
        ->and(Storage::disk('public')->exists('projects/repesca-gran-canaria-latido.webp'))->toBeFalse();
});

it('gives Alisios its new official cover image under a fresh filename, replacing the old stock photo', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-gomera-alisios')->firstOrFail();

    expect($project->image_path)->toBe('projects/la-gomera-alisios-oficial-2026.webp')
        ->and(Storage::disk('public')->exists('projects/la-gomera-alisios-oficial-2026.webp'))->toBeTrue()
        ->and(Storage::disk('public')->exists('projects/la-gomera-alisios.webp'))->toBeFalse();
});

it('gives Alisios its new official description, external route link, and CTA label, without touching its short summary', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-gomera-alisios')->firstOrFail();

    expect($project->summary)->toBe('Programa de orientación vocacional y retorno de talento para jóvenes de La Gomera.')
        ->and($project->description)->toContain('La esencia que continúa. El viento de ayer, el talento de mañana.')
        ->and($project->description)->toContain('Porque conocer nuestras raíces también puede ayudarnos a encontrar nuestro camino.')
        ->and($project->description)->toContain('Descubre ALISIOS desde dentro, conoce cada etapa del proyecto y acompáñanos en esta ruta:')
        ->and($project->description)->toContain('Vota ALISIOS y ayúdanos a mantener viva la esencia de La Gomera.')
        ->and($project->external_url)->toBe('https://www.proyectoalisios.es')
        ->and($project->external_url_label)->toBe('Conoce el proyecto ALISIOS')
        ->and($project->slug)->toBe('la-gomera-alisios')
        ->and($project->members()->orderBy('position')->pluck('name')->all())->toBe([
            'Equipo 02 · Integrante 01',
            'Equipo 02 · Integrante 02',
            'Equipo 02 · Integrante 03',
        ])
        ->and(Project::count())->toBe(9);
});

it('updates the Lanzarote finalist to its final confirmed team, exactly and in order', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'lanzarote-islas-infinitas')->firstOrFail();

    expect($project->members()->orderBy('position')->pluck('name')->all())->toBe([
        'Equipo 05 · Integrante 01',
        'Equipo 05 · Integrante 02',
        'Equipo 05 · Integrante 03',
        'Equipo 05 · Integrante 04',
    ]);
});

it('gives OCTAVA MODULAR its new official logo cover under a fresh filename', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-palma-octava-modular')->firstOrFail();

    // A different filename than the previous cover is deliberate: Cloudflare
    // caches by exact URL, so overwriting projects/la-palma-octava-modular-oficial.webp
    // in place would keep serving the stale image in production. A fresh
    // filename gets a fresh cache entry.
    expect(Project::count())->toBe(9)
        ->and($project->display_order)->toBe(6)
        ->and($project->media_state)->toBe('image')
        ->and($project->image_path)->toBe('projects/la-palma-octava-modular-logo.webp')
        ->and(Storage::disk('public')->exists('projects/la-palma-octava-modular-logo.webp'))->toBeTrue()
        ->and(Storage::disk('public')->exists('projects/la-palma-octava-modular-oficial.webp'))->toBeFalse()
        ->and(Storage::disk('public')->exists('projects/la-palma-octava-modular.webp'))->toBeFalse();
});

it('gives OCTAVA MODULAR its confirmed summary and hides the provisional placeholder description', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-palma-octava-modular')->firstOrFail();

    expect($project->summary)->toBe('Octava Modular es un operador de vivienda de emergencia: instalamos comunidades habitacionales temporales, listas para habitar, en menos de 72 horas.')
        ->and($project->description)->toBe('')
        ->and($project->project_name)->toBe('OCTAVA MODULAR')
        ->and($project->team_name)->toBe('EQUIPO OCTAVA MODULAR');
});

it('gives every finalist its confirmed pitch video and no two share the same YouTube ID', function () {
    $this->seed(ProjectSeeder::class);

    $expected = [
        'gran-canaria-ruta-sonora' => 'ax3izlWlRGU',
        'la-gomera-alisios' => 'OVafxuQYILM',
        'tenerife-pyroscan' => 'DXX1Kjbb2kM',
        'fuerteventura-alisiomed' => 'ZI8iGXN2rcM',
        'lanzarote-islas-infinitas' => 'vGqhX2cY1Wc',
        'la-palma-octava-modular' => 'vC5mDq-hJho',
        'el-hierro-mi-campo' => 'cPGhZVSTJss',
        'la-graciosa-viva' => 'FG1PXEAfH-U',
        'repesca-gran-canaria-latido' => 'iM0NJzyDI7A',
    ];

    $videoUrls = Project::query()->pluck('video_url', 'slug');

    expect($videoUrls)->toHaveCount(9);

    foreach ($expected as $slug => $id) {
        expect($videoUrls[$slug])->toBe("https://www.youtube.com/watch?v={$id}");
    }

    $ids = collect($expected)->values();
    expect($ids->unique()->count())->toBe($ids->count());
});

it('gives every finalist a real cover image on the public disk and no invented logo', function () {
    $this->seed(ProjectSeeder::class);

    Project::query()->get()->each(function (Project $project): void {
        expect($project->media_state)->toBe('image')
            ->and($project->logo_path)->toBeNull()
            ->and(Storage::disk('public')->exists($project->image_path))->toBeTrue();

        if (! in_array($project->slug, ['la-palma-octava-modular', 'gran-canaria-ruta-sonora', 'la-gomera-alisios', 'repesca-gran-canaria-latido'], true)) {
            expect($project->image_path)->toBe('projects/'.$project->slug.'.webp');
        }
    });
});

it('preserves finalist members with their positions', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'tenerife-pyroscan')->firstOrFail();

    expect($project->members()->orderBy('position')->pluck('name')->all())->toBe([
        'Equipo 03 · Integrante 01',
        'Equipo 03 · Integrante 02',
        'Equipo 03 · Integrante 03',
        'Equipo 03 · Integrante 04',
    ])
        ->and(ProjectMember::count())->toBe(32);
});

it('seeds every supplied finalist and member exactly', function () {
    $this->seed(ProjectSeeder::class);

    $expected = json_decode(
        file_get_contents(base_path('tests/Fixtures/finalistas-demo.json')),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    $actual = Project::query()
        ->with(['members' => fn ($query) => $query->orderBy('position')])
        ->orderedForDisplay()
        ->get()
        ->map(fn (Project $project) => [
            'slug' => $project->slug,
            'display_order' => $project->display_order,
            'team_name' => $project->team_name,
            'project_name' => $project->project_name,
            'island' => $project->island,
            'summary' => $project->summary,
            'description' => $project->description,
            'members' => $project->members->pluck('name')->all(),
            'media_state' => $project->media_state,
            'video_url' => $project->video_url,
            'is_fictitious' => $project->is_fictitious,
        ])
        ->all();

    expect($actual)->toBe($expected);
});

it('creates distinct member positions through a project relationship factory', function () {
    try {
        $project = Project::factory()
            ->has(ProjectMember::factory()->count(3), 'members')
            ->create();
    } catch (QueryException) {
        $project = null;
    }

    expect($project)->toBeInstanceOf(Project::class)
        ->and($project->members()->pluck('position')->unique()->count())->toBe(3);
});

it('resets member positions for each project relationship factory parent', function () {
    $projects = Project::factory()
        ->count(2)
        ->has(ProjectMember::factory()->count(3), 'members')
        ->create();

    expect($projects->map(
        fn (Project $project) => $project->members()->orderBy('position')->pluck('position')->all(),
    )->all())->toBe([
        [1, 2, 3],
        [1, 2, 3],
    ]);
});

it('assigns positions when members are attached through a factory for relationship', function () {
    $project = Project::factory()->create();

    try {
        $members = ProjectMember::factory()->count(3)->for($project)->create();
    } catch (QueryException) {
        $members = collect();
    }

    expect($members->pluck('position')->all())->toBe([1, 2, 3]);
});

it('assigns the position after the highest persisted position despite gaps', function () {
    $project = Project::factory()->create();

    ProjectMember::factory()->for($project)->create(['position' => 1]);
    ProjectMember::factory()->for($project)->create(['position' => 3]);

    try {
        $member = ProjectMember::factory()->for($project)->create();
    } catch (QueryException) {
        $member = null;
    }

    expect($member?->position)->toBe(4);
});

it('continues positions across separate factory batches for the same project', function () {
    $project = Project::factory()->create();

    try {
        $firstBatch = ProjectMember::factory()->count(2)->for($project)->create();
        $secondBatch = ProjectMember::factory()->count(2)->for($project)->create();
    } catch (QueryException) {
        $firstBatch = collect();
        $secondBatch = collect();
    }

    expect([
        $firstBatch->pluck('position')->all(),
        $secondBatch->pluck('position')->all(),
    ])->toBe([
        [1, 2],
        [3, 4],
    ]);
});

it('exposes published finalists in display order', function () {
    $this->seed(ProjectSeeder::class);

    expect(Project::query()->published()->orderedForDisplay()->pluck('display_order')->all())
        ->toBe([1, 2, 3, 4, 5, 6, 7, 8, 9]);
});

it('uses the slug for route model binding', function () {
    expect((new Project)->getRouteKeyName())->toBe('slug');
});

it('can be run repeatedly without duplicating finalists or members', function () {
    $this->seed(ProjectSeeder::class);
    $this->seed(ProjectSeeder::class);

    expect(Project::count())->toBe(9)
        ->and(ProjectMember::count())->toBe(32);
});

it('keeps the complete local seed path repeatable without creating an administrator', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(Project::count())->toBe(9)
        ->and(ProjectMember::count())->toBe(32)
        ->and(User::count())->toBe(0);
});
