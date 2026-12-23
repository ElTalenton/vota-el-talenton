<?php

use App\Livewire\ProjectPage;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Support\PublicProjectUrl;
use Database\Seeders\ProjectSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

function projectPageDocument(TestResponse $response): DOMDocument
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

    return $document;
}

function projectWithMembers(array $attributes = []): Project
{
    $project = Project::factory()->create(array_merge([
        'slug' => 'proyecto-ficticio-detalle',
        'team_name' => '[EQUIPO FICTICIO DETALLE]',
        'project_name' => '[PROYECTO FICTICIO DETALLE]',
        'island' => '[ISLA FICTICIA DETALLE]',
        'summary' => '[RESUMEN FICTICIO DETALLE.]',
        'description' => '[DESCRIPCIÓN FICTICIA DETALLE.]',
        'is_published' => true,
    ], $attributes));

    ProjectMember::factory()->for($project)->create([
        'name' => '[INTEGRANTE FICTICIO UNO]',
        'position' => 1,
    ]);
    ProjectMember::factory()->for($project)->create([
        'name' => '[INTEGRANTE FICTICIO DOS]',
        'position' => 2,
    ]);

    return $project;
}

it('renders a published project by slug with its data and encoded vote action', function () {
    $project = projectWithMembers(['slug' => 'equipo a&b']);

    $response = $this->get(PublicProjectUrl::detail($project->slug))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));

    expect(trim($xpath->evaluate('string(//main//h1)')))->toBe($project->project_name)
        ->and($xpath->query('//main//h1')->length)->toBe(1)
        ->and($xpath->query('//main//*[normalize-space()="'.$project->island.'"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[normalize-space()="'.$project->team_name.'"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[normalize-space()="'.$project->summary.'"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[normalize-space()="'.$project->description.'"]')->length)->toBe(1)
        ->and($xpath->query('//main//li[normalize-space()="[INTEGRANTE FICTICIO UNO]"]')->length)->toBe(1)
        ->and($xpath->query('//main//li[normalize-space()="[INTEGRANTE FICTICIO DOS]"]')->length)->toBe(1)
        ->and($xpath->query('//main//a[@href="/votar?proyecto=equipo%20a%26b" and normalize-space()="Votar por este proyecto"]')->length)->toBe(1);
});

it('returns not found for unknown and unpublished projects', function () {
    $project = Project::factory()->create([
        'slug' => 'candidatura-oculta',
        'is_published' => false,
    ]);

    $this->get('/proyectos/no-existe')->assertNotFound();
    $this->get(PublicProjectUrl::detail($project->slug))->assertNotFound();
});

it('revalidates publication before every subsequent Livewire render', function () {
    $project = projectWithMembers([
        'project_name' => '[PROYECTO PUBLICADO INICIAL]',
    ]);
    $component = Livewire::test(ProjectPage::class, ['project' => $project])
        ->assertOk()
        ->assertSee('[PROYECTO PUBLICADO INICIAL]');

    $project->update([
        'project_name' => '[CAMPO BORRADOR NO PUBLICABLE]',
        'is_published' => false,
    ]);

    $component->refresh()
        ->assertNotFound()
        ->assertDontSee('[CAMPO BORRADOR NO PUBLICABLE]');
});

it('keeps the public shell and required project content in semantic order', function () {
    $project = projectWithMembers();
    $xpath = new DOMXPath(projectPageDocument($this->get(PublicProjectUrl::detail($project->slug))->assertOk()));
    $parts = collect(iterator_to_array($xpath->query('//main/*[@data-project-page]/*[@data-project-part]')))
        ->map(fn (DOMElement $element): string => $element->getAttribute('data-project-part'))
        ->all();

    expect($xpath->query('//body/header')->length)->toBe(1)
        ->and($xpath->query('//body/header/following-sibling::main[@id="contenido-principal"]')->length)->toBe(1)
        ->and($xpath->query('//body/main/following-sibling::footer')->length)->toBe(1)
        ->and($parts)->toBe([
            'return-start',
            'metadata',
            'heading',
            'description',
            'cover',
            'members',
            'vote',
            'return-end',
        ])
        ->and($xpath->query('//main/*[@data-project-page]/*[1][self::nav and @aria-label="Navegación de candidatura"]//a[@href="/#proyectos" and normalize-space()="← Volver a las candidaturas"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@data-project-part="cover"]//h2[normalize-space()="El equipo"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@data-project-part="members"]//h2[normalize-space()="Integrantes"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@data-project-part="return-end"]//a[@href="/#proyectos" and normalize-space()="Volver a las candidaturas"]')->length)->toBe(1);

    expect($xpath->query('//main//iframe')->length)->toBe(0)
        ->and($xpath->query('//main//*[normalize-space()="Vídeo de presentación"]')->length)->toBe(0)
        ->and($xpath->query('//main//*[normalize-space()="Material complementario"]')->length)->toBe(0);
});

it('justifies the summary and description paragraphs', function () {
    $stylesheet = file_get_contents(resource_path('css/app.css'));

    expect($stylesheet)->toMatch('/\.project-page__description p\s*\{[^}]*text-align:\s*justify;/s');
});

it('orders members by their numeric position before rendering', function () {
    $project = Project::factory()->create(['slug' => 'equipo-ordenado']);
    ProjectMember::factory()->for($project)->create(['name' => '[TERCERA]', 'position' => 30]);
    ProjectMember::factory()->for($project)->create(['name' => '[PRIMERA]', 'position' => 10]);
    ProjectMember::factory()->for($project)->create(['name' => '[SEGUNDA]', 'position' => 20]);

    $xpath = new DOMXPath(projectPageDocument($this->get('/proyectos/equipo-ordenado')->assertOk()));
    $members = collect(iterator_to_array($xpath->query('//main//*[@data-project-part="members"]//ol/li')))
        ->map(fn (DOMElement $member): string => trim($member->textContent))
        ->all();

    expect($members)->toBe(['[PRIMERA]', '[SEGUNDA]', '[TERCERA]']);
});

it('shows the cover fallback when no safe existing file is available', function () {
    Storage::fake('public');
    $project = projectWithMembers([
        'media_state' => 'image',
        'logo_path' => 'projects/missing-logo.svg',
        'image_path' => 'https://example.test/remote.jpg',
    ]);
    $response = $this->get(PublicProjectUrl::detail($project->slug))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));

    expect($xpath->query(sprintf(
        '//main//*[@data-project-part="cover"]/*[contains(concat(" ", normalize-space(@class), " "), " project-page__material-fallback ")]//*[contains(concat(" ", normalize-space(@class), " "), " project-name-fallback__name ")][normalize-space()="%s"]',
        $project->project_name,
    ))->length)->toBe(1)
        ->and($xpath->query('//main//*[@data-project-part="cover"]//img')->length)->toBe(0);

    $response->assertDontSee('https://example.test/remote.jpg', false);
});

it('renders existing logo and image paths from the controlled public disk', function () {
    Storage::fake('public');
    Storage::disk('public')->put('projects/logo.svg', '<svg></svg>');
    Storage::disk('public')->put('projects/image.webp', 'fake-image');
    $project = projectWithMembers([
        'logo_path' => 'projects/logo.svg',
        'image_path' => 'projects/image.webp',
    ]);
    $xpath = new DOMXPath(projectPageDocument($this->get(PublicProjectUrl::detail($project->slug))->assertOk()));
    $images = $xpath->query('//main//*[@data-project-part="cover"]//img');

    expect($images->length)->toBe(2)
        ->and($images->item(0)->getAttribute('src'))->toBe(Storage::disk('public')->url('projects/logo.svg'))
        ->and($images->item(0)->getAttribute('alt'))->toBe('Logotipo de '.$project->project_name)
        ->and($images->item(1)->getAttribute('src'))->toBe(Storage::disk('public')->url('projects/image.webp'))
        ->and($images->item(1)->getAttribute('alt'))->toBe('Imagen de presentación del proyecto '.$project->project_name)
        ->and($images->item(0)->getAttribute('loading'))->toBe('lazy')
        ->and($images->item(1)->getAttribute('decoding'))->toBe('async')
        ->and($xpath->query('//main//*[@data-project-part="cover"]/*[contains(concat(" ", normalize-space(@class), " "), " project-page__material-fallback ")]')->length)->toBe(0);
});

it('renders each real finalist cover image from the actual public disk', function () {
    $this->seed(ProjectSeeder::class);

    foreach (Project::query()->get() as $project) {
        $xpath = new DOMXPath(projectPageDocument($this->get(PublicProjectUrl::detail($project->slug))->assertOk()));
        $image = $xpath->query('//main//*[@data-project-part="cover"]//img')->item(0);

        expect($image)->toBeInstanceOf(DOMElement::class)
            ->and($image->getAttribute('src'))->toBe(Storage::disk('public')->url($project->image_path))
            ->and($xpath->query('//main//*[@data-project-part="cover"]//img')->length)->toBe(1)
            ->and($xpath->query('//main//*[@data-project-part="cover"]/*[contains(concat(" ", normalize-space(@class), " "), " project-page__material-fallback ")]')->length)->toBe(0);
    }
});

it('renders the OCTAVA MODULAR detail page cover with its official image, not a fallback', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-palma-octava-modular')->firstOrFail();
    $response = $this->get(PublicProjectUrl::detail('la-palma-octava-modular'))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));
    $image = $xpath->query('//main//*[@data-project-part="cover"]//img')->item(0);

    expect($image)->toBeInstanceOf(DOMElement::class)
        ->and($image->getAttribute('src'))->toBe(Storage::disk('public')->url($project->image_path))
        ->and($xpath->query('//main//*[@data-project-part="cover"]/*[contains(concat(" ", normalize-space(@class), " "), " project-page__material-fallback ")]')->length)->toBe(0);

    $response->assertDontSee('Awara');
});

it('renders Ruta Sonora under its new official Salitre Records name at its unchanged slug', function () {
    $this->seed(ProjectSeeder::class);

    $response = $this->get(PublicProjectUrl::detail('gran-canaria-ruta-sonora'))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));

    expect(trim($xpath->evaluate('string(//main//h1)')))->toBe('Ruta Sonora (Salitre Records)')
        ->and(trim($xpath->evaluate('string(//head/title)')))->toBe('Ruta Sonora (Salitre Records) | El Talentón 2026')
        ->and($xpath->evaluate('string(//head/meta[@name="description"]/@content)'))
        ->toBe('Ruta Sonora (Salitre Records), del equipo Equipo Ruta Sonora, candidatura de El Talentón 2026.')
        ->and($xpath->query('//main//h1[normalize-space()="Ruta Sonora"]')->length)->toBe(0);
});

it('renders LATIDOS under its new name at its unchanged historical slug', function () {
    $this->seed(ProjectSeeder::class);

    $response = $this->get(PublicProjectUrl::detail('repesca-gran-canaria-latido'))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));

    expect(trim($xpath->evaluate('string(//main//h1)')))->toBe('LATIDOS')
        ->and(trim($xpath->evaluate('string(//head/title)')))->toBe('LATIDOS | El Talentón 2026')
        ->and($xpath->query('//main//h1[normalize-space()="LATIDO"]')->length)->toBe(0);

    expect(Project::count())->toBe(9);
});

it('renders the Alisios detail page with its new cover, multi-paragraph description, and external route link', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-gomera-alisios')->firstOrFail();
    $response = $this->get(PublicProjectUrl::detail('la-gomera-alisios'))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));

    $image = $xpath->query('//main//*[@data-project-part="cover"]//img')->item(0);
    $link = $xpath->query('//main//a[@href="https://www.proyectoalisios.es"]')->item(0);

    expect($image)->toBeInstanceOf(DOMElement::class)
        ->and($image->getAttribute('src'))->toBe(Storage::disk('public')->url($project->image_path))
        ->and($xpath->query('//main//*[@data-project-part="description"]//p')->length)->toBeGreaterThan(1)
        ->and($xpath->evaluate('string(//main//*[@data-project-part="description"])'))
        ->toContain('Porque conocer nuestras raíces también puede ayudarnos a encontrar nuestro camino.')
        ->and($link)->toBeInstanceOf(DOMElement::class)
        ->and(trim((string) $link->firstChild?->textContent))->toBe('Conoce el proyecto ALISIOS')
        ->and($link->getAttribute('target'))->toBe('_blank')
        ->and($link->getAttribute('rel'))->toContain('noopener');
});

it('defers every confirmed pitch video until consent for external content exists', function (string $slug, string $id) {
    $this->seed(ProjectSeeder::class);

    $response = $this->get(PublicProjectUrl::detail($slug))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));
    $video = $xpath->query('//main//*[@data-project-part="video"]//*[@data-external-media]')->item(0);

    expect($video)->toBeInstanceOf(DOMElement::class)
        ->and($video->getAttribute('data-external-media-src'))->toBe("https://www.youtube-nocookie.com/embed/{$id}")
        ->and($video->getAttribute('data-external-media-src'))->not->toContain('autoplay=1')
        ->and($xpath->query('//main//*[@data-project-part="video"]//iframe')->length)->toBe(0)
        ->and($xpath->query('//main//*[@data-project-part="video"]//*[@data-cookie-open and normalize-space()="Configurar cookies"]')->length)->toBe(1);
})->with([
    ['gran-canaria-ruta-sonora', 'ax3izlWlRGU'],
    ['la-gomera-alisios', 'OVafxuQYILM'],
    ['tenerife-pyroscan', 'DXX1Kjbb2kM'],
    ['fuerteventura-alisiomed', 'ZI8iGXN2rcM'],
    ['lanzarote-islas-infinitas', 'vGqhX2cY1Wc'],
    ['la-palma-octava-modular', 'vC5mDq-hJho'],
    ['el-hierro-mi-campo', 'cPGhZVSTJss'],
    ['la-graciosa-viva', 'FG1PXEAfH-U'],
    ['repesca-gran-canaria-latido', 'iM0NJzyDI7A'],
]);

it('never embeds a video for a non-YouTube video_url', function () {
    $project = projectWithMembers(['video_url' => 'https://example.com/watch?v=ax3izlWlRGU']);

    $response = $this->get(PublicProjectUrl::detail($project->slug))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));

    expect($xpath->query('//main//*[@data-project-part="video"]')->length)->toBe(0);
});

it('rejects a lookalike YouTube host instead of embedding it', function () {
    $project = projectWithMembers(['video_url' => 'https://youtube.com.evil.example/watch?v=ax3izlWlRGU']);

    $response = $this->get(PublicProjectUrl::detail($project->slug))->assertOk();
    $xpath = new DOMXPath(projectPageDocument($response));

    expect($xpath->query('//main//*[@data-project-part="video"]')->length)->toBe(0);
});

it('uses project-specific SEO and home-aware shared header anchors', function () {
    $project = projectWithMembers();
    $detailXPath = new DOMXPath(projectPageDocument($this->get(PublicProjectUrl::detail($project->slug))->assertOk()));
    $homeXPath = new DOMXPath(projectPageDocument($this->get('/')->assertOk()));

    expect(trim($detailXPath->evaluate('string(//head/title)')))->toBe($project->project_name.' | El Talentón 2026')
        ->and($detailXPath->evaluate('string(//head/meta[@name="description"]/@content)'))
        ->toBe($project->project_name.', del equipo '.$project->team_name.', candidatura de El Talentón 2026.')
        ->and($detailXPath->query('//header//a[@href="/#proyectos" and normalize-space()="Los proyectos"]')->length)->toBe(1)
        ->and($detailXPath->query('//header//a[@href="/#pasos" and normalize-space()="Cómo se vota"]')->length)->toBe(1)
        ->and($homeXPath->query('//header//a[@href="#proyectos" and normalize-space()="Los proyectos"]')->length)->toBe(1)
        ->and($homeXPath->query('//header//a[@href="#pasos" and normalize-space()="Cómo se vota"]')->length)->toBe(1);
});

it('does not publish voting claims results or account interfaces', function () {
    $project = projectWithMembers();

    $this->get(PublicProjectUrl::detail($project->slug))
        ->assertOk()
        ->assertDontSee('Un voto por persona')
        ->assertDontSee('/resultados', false)
        ->assertDontSee('ranking', false)
        ->assertDontSee('recuento', false)
        ->assertDontSee('Iniciar sesión')
        ->assertDontSee('Registrarse')
        ->assertDontSee('Crear cuenta');
});
