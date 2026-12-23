<?php

use App\Models\Project;
use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use Database\Seeders\ProjectSeeder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => null,
        'closes_at' => null,
        'timezone' => 'Atlantic/Canary',
    ]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('shows registration closed and removes reservation fields and links from the public archive', function () {
    config(['app.vota_archive_closed' => true]);
    $project = Project::factory()->create(['is_published' => true]);

    $response = $this->get('/')->assertOk()->assertSee('Inscripción cerrada');
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//*[@id="inscripcion"]//form | //*[@id="inscripcion"]//input | //a[contains(@href, "#inscripcion")]')->length)->toBe(0);
    $response->assertDontSee('Reservar plaza')->assertDontSee('Reserva tu plaza');

    foreach (['/votar', '/aviso-legal', '/proyectos/'.$project->slug] as $path) {
        $this->get($path)->assertOk()
            ->assertDontSee('#inscripcion')
            ->assertDontSee('Reservar plaza');
    }
});

function homePageDocument(TestResponse $response): DOMDocument
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

    return $document;
}

it('renders the El Talentón public shell in semantic order', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//body/header')->length)->toBe(1)
        ->and($xpath->query('//body/header/following-sibling::main[@id="contenido-principal"]')->length)->toBe(1)
        ->and($xpath->query('//body/main/following-sibling::footer')->length)->toBe(1)
        ->and(trim($xpath->evaluate('string(//main//h1)')))->toBe('Vive la Gran Final Regional de El Talentón')
        ->and($xpath->query('//main//h1')->length)->toBe(1);
});

it('renders the nine published finalists exactly once in display order', function () {
    $this->seed(ProjectSeeder::class);

    Project::factory()->create([
        'project_name' => '[PROYECTO NO PUBLICADO]',
        'display_order' => 0,
        'is_published' => false,
    ]);

    $expectedProjectNames = Project::query()
        ->where('is_published', true)
        ->orderBy('display_order')
        ->pluck('project_name')
        ->all();

    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));
    $renderedProjectNames = collect(iterator_to_array($xpath->query('//section[@id="proyectos"]//article//h3')))
        ->map(fn (DOMElement $heading): string => trim($heading->textContent))
        ->all();

    expect($expectedProjectNames)->toHaveCount(9)
        ->and($renderedProjectNames)->toBe($expectedProjectNames)
        ->and(array_count_values($renderedProjectNames))->each->toBe(1);

    $response->assertDontSee('[PROYECTO NO PUBLICADO]');
});

it('renders the approved home chapters and the supplied poster once', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//main//*[@data-home-page]')->length)->toBe(1)
        ->and($xpath->query('//main//section[contains(concat(" ", normalize-space(@class), " "), " home-status-a2 ") and not(@id)]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@id="estado-votacion" and contains(concat(" ", normalize-space(@class), " "), " home-status-a2__card ")]')->length)->toBe(1)
        ->and($xpath->query('//main//section[@id="pasos"]')->length)->toBe(1)
        ->and($xpath->query('//main//section[@id="proyectos"]')->length)->toBe(1)
        ->and($xpath->query('//main//section[@id="votar"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@data-chapter-curve]')->length)->toBe(4)
        ->and($xpath->query('//main//img[@src="/images/brand/cartel-final-regional-2026-final.webp" and @alt="Cartel oficial El Talentón Hackathon 2026"]')->length)->toBe(1)
        ->and($xpath->query('//main//img[@src="/images/brand/cartel-2026.webp?v=1"]')->length)->toBe(0);
});

it('places the complete Gran Final programme between the finalists and the reservation form', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $programme = $xpath->query('//main//section[@id="programa"]')->item(0);

    expect($programme)->not->toBeNull()
        ->and(trim($xpath->evaluate('string(.//h2)', $programme)))->toBe('Gran Final Regional El Talentón Junior 2026')
        ->and(trim($xpath->evaluate('string(.//*[contains(@class, "home-programme__details")])', $programme)))->toContain('Sábado, 12 de septiembre de 2026')
        ->toContain('Teatro Circo de Marte · Santa Cruz de La Palma')
        ->toContain('De 17:00 a 20:00 horas');

    $times = collect(iterator_to_array($xpath->query('.//time', $programme)))
        ->map(fn (DOMElement $time): string => trim($time->textContent))
        ->all();
    $headings = collect(iterator_to_array($xpath->query('.//ol//h3', $programme)))
        ->map(fn (DOMElement $heading): string => trim($heading->textContent))
        ->all();

    expect($times)->toBe(['16:45 h', '17:00 h', '17:25 h', '17:35 h', '19:00 h', '19:45 h', '20:00 h'])
        ->and($headings)->toBe([
            'Apertura de puertas',
            'Apertura institucional',
            'Conexión con China',
            'Presentación de los proyectos finalistas',
            'Show especial de Adri y Rod',
            'Entrega de premios y clausura',
            'Final de fiesta en la Plaza de Santo Domingo',
        ])
        ->and($xpath->query('//section[@id="proyectos"]/following::section[@id="programa"][1]')->length)->toBe(1)
        ->and($xpath->query('//section[@id="programa"]/following::section[@id="inscripcion"][1]')->length)->toBe(1);
});

it('structures the hero poster as a figure with the caption outside the image, never overlapping it', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $figure = $xpath->query('//main//figure[contains(@class, "home-hero-a2__poster")]')->item(0);
    expect($figure)->not->toBeNull();

    $img = $xpath->query('.//img', $figure)->item(0);
    $caption = $xpath->query('.//figcaption[contains(@class, "home-hero-a2__poster-plaque")]', $figure)->item(0);

    expect($img)->not->toBeNull()
        ->and($caption)->not->toBeNull()
        ->and(trim($caption->textContent))->toBe('Cartel oficial 2026');

    // The caption must come after the image in document order (normal flow, not absolutely
    // positioned over it), so it can never overlap the poster's institutional logo strip.
    $descendants = $xpath->query('.//*', $figure);
    $imgPos = null;
    $captionPos = null;
    foreach ($descendants as $index => $node) {
        if ($node === $img) {
            $imgPos = $index;
        }
        if ($node === $caption) {
            $captionPos = $index;
        }
    }
    expect($imgPos)->not->toBeNull()
        ->and($captionPos)->not->toBeNull()
        ->and($captionPos)->toBeGreaterThan($imgPos);
});

it('uses the approved verification claim and a demo-safe upcoming status', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));
    $approvedClaim = 'Un voto por correo verificado con controles adicionales';

    expect($xpath->query(sprintf('//main//*[normalize-space()="%s"]', $approvedClaim))->length)->toBe(1);

    $response
        ->assertSee('Próximamente')
        ->assertSee('La votación se abrirá próximamente')
        ->assertDontSee('Votación abierta')
        ->assertDontSee('Ya puedes votar')
        ->assertDontSee('Un voto por persona');
});

it('fails closed with a temporary error when the configured voting window is missing', function () {
    VotingWindow::query()->delete();

    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $response
        ->assertSee('Incidencia')
        ->assertSee('No podemos registrar votos ahora')
        ->assertDontSee('La votación se abrirá próximamente')
        ->assertDontSee('Votación abierta');

    expect($xpath->query('//a[starts-with(@href, "/votar")]')->length)->toBe(0)
        ->and($xpath->query('//header//a[@href="#inscripcion" and normalize-space()="Reservar plaza"]')->length)->toBe(1);
});

it('derives upcoming from null or future opening dates', function (?string $opensAt) {
    VotingWindow::query()->sole()->update(['opens_at' => $opensAt]);

    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $response
        ->assertSee('Próximamente')
        ->assertSee('La votación se abrirá próximamente')
        ->assertDontSee('Votación abierta');

    expect($xpath->query('//a[starts-with(@href, "/votar")]')->length)->toBe(0);
})->with([
    'opening not configured' => null,
    'future opening' => '2026-08-13 18:00:01 UTC',
]);

it('activates every public vote entry point while the configured window is open', function () {
    $this->seed(ProjectSeeder::class);
    Project::query()->where('display_order', 1)->sole()->update(['slug' => 'equipo a&b?#/final']);
    VotingWindow::query()->sole()->update([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 19:00:00 UTC',
    ]);

    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $response
        ->assertSee('Votación abierta')
        ->assertSee('Ya puedes votar')
        ->assertDontSee('La votación se abrirá próximamente');

    expect($xpath->query('//a[starts-with(@href, "/votar")]')->length)->toBe(10)
        ->and($xpath->query('//header//a[@href="#inscripcion" and normalize-space()="Reservar plaza"]')->length)->toBe(1)
        ->and($xpath->query('//section[@id="proyectos"]//a[starts-with(@href, "/votar?proyecto=")]')->length)->toBe(9)
        ->and($xpath->query('//section[@id="proyectos"]//a[@href="/votar?proyecto=equipo%20a%26b%3F%23%2Ffinal"]')->length)->toBe(1)
        ->and($xpath->query('//section[@id="votar"]//a[@href="/votar" and @aria-label="Ir a votar — Votación disponible"]')->length)->toBe(1);
});

it('closes every public vote entry point when the configured window has ended', function () {
    $this->seed(ProjectSeeder::class);
    VotingWindow::query()->sole()->update([
        'opens_at' => '2026-08-13 16:00:00 UTC',
        'closes_at' => '2026-08-13 18:00:00 UTC',
    ]);

    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $response
        ->assertSee('Votación cerrada')
        ->assertSee('El plazo ha terminado')
        ->assertDontSee('Ya puedes votar');

    expect($xpath->query('//a[starts-with(@href, "/votar")]')->length)->toBe(0)
        ->and($xpath->query('//header//a[@href="#inscripcion" and normalize-space()="Reservar plaza"]')->length)->toBe(1);
});

it('fails closed when the configured voting window cannot be queried', function () {
    Schema::rename('voting_windows', 'voting_windows_unavailable');

    try {
        $response = $this->get('/')->assertOk();
        $xpath = new DOMXPath(homePageDocument($response));

        $response
            ->assertSee('Incidencia')
            ->assertSee('No podemos registrar votos ahora')
            ->assertDontSee('La votación se abrirá próximamente');

        expect($xpath->query('//a[starts-with(@href, "/votar")]')->length)->toBe(0);
    } finally {
        Schema::rename('voting_windows_unavailable', 'voting_windows');
    }
});

it('links every finalist card to its encoded detail interface and the upcoming status', function () {
    $this->seed(ProjectSeeder::class);

    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    foreach (Project::query()->where('is_published', true)->orderBy('display_order')->get() as $project) {
        $projectCard = $xpath->query(sprintf(
            '//section[@id="proyectos"]//article[.//h3[normalize-space()="%s"]]',
            $project->project_name,
        ));

        expect($projectCard->length)->toBe(1)
            ->and($xpath->query(sprintf(
                './/a[@href="/proyectos/%s" and @aria-label="Conocer el proyecto: %s"]',
                $project->slug,
                $project->project_name,
            ), $projectCard->item(0))->length)->toBe(1)
            ->and($xpath->query(sprintf(
                './/a[@href="#estado-votacion" and @aria-label="Votar este: %s — Votación próximamente" and normalize-space()="Votar este"]',
                $project->project_name,
            ), $projectCard->item(0))->length)->toBe(1);
    }

    expect($xpath->query('//section[@id="proyectos"]//a[starts-with(@aria-label, "Conocer el proyecto: ")]')->length)->toBe(9)
        ->and($xpath->query('//section[@id="proyectos"]//a[normalize-space()="Votar este"]')->length)->toBe(9);
});

it('renders every finalist real cover image with a descriptive alt and no placeholder blobs', function () {
    $this->seed(ProjectSeeder::class);

    $xpath = new DOMXPath(homePageDocument($this->get('/')->assertOk()));

    foreach (Project::query()->where('is_published', true)->get() as $project) {
        $projectCard = $xpath->query(sprintf(
            '//section[@id="proyectos"]//article[.//h3[normalize-space()="%s"]]',
            $project->project_name,
        ))->item(0);

        expect($projectCard)->not->toBeNull()
            ->and($xpath->query(sprintf(
                './/img[@src="%s" and @alt="Imagen de presentación del proyecto %s"]',
                Storage::disk('public')->url($project->image_path),
                $project->project_name,
            ), $projectCard)->length)->toBe(1)
            ->and($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " project-card__blob ")]', $projectCard)->length)->toBe(0);
    }
});

it('renders the OCTAVA MODULAR home card with its official cover image, not a fallback', function () {
    $this->seed(ProjectSeeder::class);

    $project = Project::query()->where('slug', 'la-palma-octava-modular')->firstOrFail();
    $xpath = new DOMXPath(homePageDocument($this->get('/')->assertOk()));
    $projectCard = $xpath->query('//section[@id="proyectos"]//article[.//h3[normalize-space()="OCTAVA MODULAR"]]')->item(0);

    expect($projectCard)->not->toBeNull()
        ->and($xpath->query(sprintf(
            './/img[@src="%s" and @alt="Imagen de presentación del proyecto %s"]',
            Storage::disk('public')->url($project->image_path),
            $project->project_name,
        ), $projectCard)->length)->toBe(1)
        ->and($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " project-name-fallback ")]', $projectCard)->length)->toBe(0)
        ->and($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " project-card__blob ")]', $projectCard)->length)->toBe(0);

    $this->get('/')->assertDontSee('Awara');
});

it('shows OCTAVA MODULAR confirmed summary on its home card and never the provisional placeholder', function () {
    $this->seed(ProjectSeeder::class);

    $this->get('/')
        ->assertOk()
        ->assertSee('Octava Modular es un operador de vivienda de emergencia', false)
        ->assertDontSee('Contenido en revisión')
        ->assertDontSee('Estamos actualizando la información');
});

it('keeps HOME free of embedded pitch videos even though every finalist now has one', function () {
    $this->seed(ProjectSeeder::class);

    $xpath = new DOMXPath(homePageDocument($this->get('/')->assertOk()));

    expect(Project::count())->toBe(9)
        ->and($xpath->query('//iframe')->length)->toBe(0);
});

it('falls back to the placeholder media treatment when a finalist has no cover image', function () {
    Project::factory()->create([
        'project_name' => '[PROYECTO SIN IMAGEN]',
        'display_order' => 1,
    ]);

    $xpath = new DOMXPath(homePageDocument($this->get('/')->assertOk()));
    $projectCard = $xpath->query('//section[@id="proyectos"]//article[.//h3[normalize-space()="[PROYECTO SIN IMAGEN]"]]')->item(0);

    expect($projectCard)->not->toBeNull()
        ->and($xpath->query('.//img[contains(concat(" ", normalize-space(@class), " "), " project-card__image ")]', $projectCard)->length)->toBe(0)
        ->and($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " project-card__blob ")]', $projectCard)->length)->toBe(2);
});

it('encodes reserved slug characters in the project detail path', function () {
    $project = Project::factory()->create([
        'slug' => 'equipo-a&b?#',
        'project_name' => '[PROYECTO CON URL RESERVADA]',
        'display_order' => 1,
    ]);

    $xpath = new DOMXPath(homePageDocument($this->get('/')->assertOk()));
    $projectCard = $xpath->query('//section[@id="proyectos"]//article[.//h3[normalize-space()="[PROYECTO CON URL RESERVADA]"]]');

    expect($projectCard->length)->toBe(1)
        ->and($xpath->query(
            './/a[@href="/proyectos/equipo-a%26b%3F%23"]',
            $projectCard->item(0),
        )->length)->toBe(1)
        ->and($xpath->query(sprintf(
            './/a[@aria-label="Conocer el proyecto: %s"]',
            $project->project_name,
        ), $projectCard->item(0))->length)->toBe(1);
});

it('encodes the project slug when a future state enables card voting', function () {
    $project = Project::factory()->make([
        'slug' => 'equipo a&b?#/final',
        'project_name' => '[PROYECTO CON VOTO FUTURO]',
        'display_order' => 1,
    ]);

    $html = Blade::render(
        '<x-home.project-card :project="$project" :vote-action="$voteAction" />',
        [
            'project' => $project,
            'voteAction' => [
                'href' => '/votar',
                'statusLabel' => 'Demostración de voto disponible',
                'linksToProjectVote' => true,
            ],
        ],
    );
    $xpath = new DOMXPath(homePageDocument(new TestResponse(response($html))));

    expect($xpath->query('//a[@href="/votar?proyecto=equipo%20a%26b%3F%23%2Ffinal" and @aria-label="Votar este: [PROYECTO CON VOTO FUTURO] — Demostración de voto disponible"]')->length)->toBe(1);
});

it('keeps every vote action informational and its visible label in its accessible name while upcoming', function () {
    $this->seed(ProjectSeeder::class);

    $xpath = new DOMXPath(homePageDocument($this->get('/')->assertOk()));

    expect($xpath->query('//a[starts-with(@href, "/votar")]')->length)->toBe(0)
        ->and($xpath->query('//header//a[@href="#inscripcion" and normalize-space()="Reservar plaza"]')->length)->toBe(1)
        ->and($xpath->query('//section[@id="proyectos"]//a[@href="#estado-votacion" and starts-with(@aria-label, "Votar este: ") and contains(@aria-label, " — Votación próximamente")]')->length)->toBe(9)
        ->and($xpath->query('//section[@id="votar"]//a[@href="#estado-votacion" and @aria-label="Ir a votar — Votación próximamente" and contains(normalize-space(), "Ir a votar")]')->length)->toBe(1);
});

it('offers a skip link and the approved public navigation targets', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//a[@href="#contenido-principal" and normalize-space()="Saltar al contenido principal"]')->length)->toBe(1)
        ->and($xpath->query('//header//nav[@aria-label="Navegación principal"]')->length)->toBe(1)
        ->and($xpath->query('//header//a[@href="#proyectos" and normalize-space()="Los proyectos"]')->length)->toBe(1)
        ->and($xpath->query('//header//a[@href="#pasos" and normalize-space()="Cómo se vota"]')->length)->toBe(1)
        ->and($xpath->query('//header//a[@href="#inscripcion" and normalize-space()="Reservar plaza"]')->length)->toBe(1)
        ->and($xpath->query('//*[@id="pasos"]')->length)->toBe(1);
});

it('uses the supplied brand assets with accessible alternatives', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//header//img[@src="/images/brand/logo-azul.png" and @alt="El Talentón"]')->length)->toBe(1)
        ->and($xpath->query('//footer//img[@src="/images/brand/logo-blanco.png" and @alt="El Talentón"]')->length)->toBe(1);
});

it('renders the public legal footer links and cookie settings control', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));
    $links = collect(iterator_to_array($xpath->query('//footer//a')))
        ->map(fn (DOMElement $link): string => trim($link->textContent));

    expect($links->all())->toBe([
        'Aviso legal',
        'Privacidad',
        'Cookies',
        'eltalenton.com',
    ]);

    expect($xpath->query('//footer//*[@data-cookie-open and normalize-space()="Configurar cookies"]')->length)->toBe(1);
});

it('keeps the public header call to action at the approved type size', function () {
    $stylesheet = file_get_contents(resource_path('css/app.css'));

    expect($stylesheet)->toMatch('/\.button\s*\{[^}]*font-size:\s*1rem;/s');
});

it('constrains the status card to its desktop column while allowing narrow layouts', function () {
    $stylesheet = file_get_contents(resource_path('css/app.css'));

    expect($stylesheet)->toMatch('/\.home-status-a2__card\s*\{[^}]*width:\s*100%;[^}]*max-width:\s*680px;[^}]*flex:\s*0 1 680px;/s');
});

it('offsets the raised voting status target below the sticky header', function () {
    $stylesheet = file_get_contents(resource_path('css/app.css'));

    expect($stylesheet)->toMatch('/\.home-status-a2__card\s*\{[^}]*scroll-margin-top:\s*clamp\(144px,\s*12cqw,\s*172px\);/s');
});

it('does not install compact header behavior when reduced motion is requested', function () {
    $script = file_get_contents(resource_path('js/app.js'));
    $reducedMotionGuard = strpos($script, "if (window.matchMedia('(prefers-reduced-motion: reduce)').matches)");
    $scrollListener = strpos($script, "window.addEventListener('scroll'");

    expect($reducedMotionGuard)->not->toBeFalse()
        ->and($scrollListener)->not->toBeFalse()
        ->and($reducedMotionGuard)->toBeLessThan($scrollListener)
        ->and($script)->toContain("publicHeader.removeAttribute('data-compact');\n        return;");
});

it('declares an unambiguous only-light color scheme so browsers cannot force-dark the page', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    // Exactly one meta tag, using the strict "only light" form — bare
    // "light" is a preference some Android browsers still override;
    // "only light" is the unambiguous opt-out from auto-dark re-theming.
    expect($xpath->query('//head/meta[@name="color-scheme"]')->length)->toBe(1)
        ->and($xpath->query('//head/meta[@name="color-scheme" and @content="only light"]')->length)->toBe(1)
        ->and($xpath->query('//head/meta[@name="color-scheme" and @content="light dark"]')->length)->toBe(0);

    // Declared at the true document root, not just the body, since some
    // browsers evaluate their auto-dark heuristic before per-element CSS
    // resolves.
    expect($xpath->query('//html[contains(@style, "color-scheme: only light")]')->length)->toBe(1)
        ->and($xpath->query('//html[contains(concat(" ", normalize-space(@class), " "), " dark ")]')->length)->toBe(0);

    $stylesheet = file_get_contents(resource_path('css/app.css'));
    expect($stylesheet)->toMatch('/html:has\(body\.public-page\)\s*\{[^}]*color-scheme:\s*only light;/s')
        ->and($stylesheet)->toMatch('/\.public-page\s*\{[^}]*color-scheme:\s*only light;/s')
        ->and($stylesheet)->not->toContain('light only');
});

it('keeps the brand palette tokens intact', function () {
    $stylesheet = file_get_contents(resource_path('css/app.css'));

    expect($stylesheet)->toContain('--public-color-white: #fff;')
        ->and($stylesheet)->toContain('--public-color-brand: #144e8d;')
        ->and($stylesheet)->toContain('--public-color-brand-deep: #0f3e73;')
        ->and($stylesheet)->toContain('--public-color-yellow: #fcce00;')
        ->and($stylesheet)->toContain('--public-color-orange: #f98500;')
        ->and($stylesheet)->toContain('--public-color-ink: #10233a;');
});

it('collapses the header nav links behind a mobile toggle without hiding them from the DOM', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//header//button[@aria-controls="public-header-nav"]')->length)->toBe(1)
        ->and($xpath->query('//header//nav[@id="public-header-nav"]//a[normalize-space()="Los proyectos"]')->length)->toBe(1)
        ->and($xpath->query('//header//nav[@id="public-header-nav"]//a[normalize-space()="Cómo se vota"]')->length)->toBe(1);
});

it('hides the code-expiry note while voting is not yet open and shows it once it is', function () {
    $this->get('/')->assertOk()->assertDontSee('El voto se puede retomar');

    VotingWindow::query()->sole()->update([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 19:00:00 UTC',
    ]);

    $this->get('/')->assertOk()->assertSee('El voto se puede retomar');
});

it('does not publish prototype or prohibited claims', function () {
    $this->get('/')
        ->assertOk()
        ->assertDontSee('Un voto por persona')
        ->assertDontSee('[APERTURA PENDIENTE DEL CLIENTE]')
        ->assertDontSee('[CIERRE PENDIENTE DEL CLIENTE]')
        ->assertDontSee('Estado mostrado solo como demostración de diseño.')
        ->assertDontSee('Contenido, imágenes y nombres son ficticios en esta maqueta.')
        ->assertDontSee('Imagen pendiente')
        ->assertDontSee('Maqueta de diseño con contenido ficticio.')
        ->assertDontSee('support.js')
        ->assertDontSee('DCLogic')
        ->assertDontSee('projects.js')
        ->assertDontSee('<x-dc', false)
        ->assertDontSee('<sc-for', false)
        ->assertDontSee('elementor')
        ->assertDontSee('/resultados')
        ->assertDontSee('ranking', false);
});

it('shows the Repesca Gran Canaria card under its new LATIDOS name with its EQUIPO-prefixed team name and no bare duplicate', function () {
    $this->seed(ProjectSeeder::class);
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $card = $xpath->query('//article[.//h3[normalize-space()="LATIDOS"]]')->item(0);

    expect($card)->not->toBeNull()
        ->and(trim($xpath->evaluate('string(.//p[contains(@class, "project-card__team")])', $card)))->toBe('EQUIPO LATIDOS')
        ->and($xpath->query('//article//h3[normalize-space()="LATIDO"]')->length)->toBe(0)
        ->and($xpath->query('//p[contains(@class, "project-card__team")][normalize-space()="LATIDOS"]')->length)->toBe(0);
});

it('shows Ruta Sonora on the home card under its new official Salitre Records name', function () {
    $this->seed(ProjectSeeder::class);
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//article[.//h3[normalize-space()="Ruta Sonora (Salitre Records)"]]')->length)->toBe(1)
        ->and($xpath->query('//article//h3[normalize-space()="Ruta Sonora"]')->length)->toBe(0);
});

it('renders the institutional logos footer exactly once with no Organizan/Colaboran headings', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    expect($xpath->query('//section[contains(@class, "institutional-footer")]')->length)->toBe(1)
        ->and($xpath->query('//main/following-sibling::footer')->length)->toBe(1)
        ->and($xpath->query('//footer/following-sibling::section[contains(@class, "institutional-footer")]')->length)->toBe(1)
        ->and($xpath->query('//*[contains(@class, "institutional-footer__label")]')->length)->toBe(0);

    $this->get('/')->assertOk()
        ->assertDontSee('Organizan')
        ->assertDontSee('Colaboran');
});

it('never renders La Grada in the institutional footer', function () {
    $this->get('/')
        ->assertOk()
        ->assertDontSee('La Grada')
        ->assertDontSee('la_grada', false)
        ->assertDontSee('La_grada', false);
});

it('renders every institutional logo exactly once, in the exact order of the final regional poster', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $images = $xpath->query('//section[contains(@class, "institutional-footer")]//img');

    $expectedOrder = [
        '/images/institutional/organiza-gobierno-canarias-islas-iguales.png',
        '/images/institutional/organiza-gobierno-canarias-sce.png',
        '/images/institutional/organiza-red-cide.png',
        '/images/brand/logo-azul.png',
        '/images/institutional/colabora-escudo-negro.png',
        '/images/institutional/colabora-cabildo-la-gomera.png',
        '/images/institutional/colabora-cabildo-el-hierro.png',
        '/images/institutional/colabora-juventud-canaria-com.png',
        '/images/institutional/colabora-cabildo-fuerteventura.png',
        '/images/institutional/colabora-centro-insular-juventud.png',
        '/images/institutional/colabora-universidad-la-laguna.png',
        '/images/institutional/colabora-fundacion-ull.png',
        '/images/institutional/colabora-ayto-la-laguna.png',
        '/images/institutional/colabora-ayto-las-palmas-gc.png',
        '/images/institutional/colabora-lpgc-tu-ciudad.png',
        '/images/institutional/colabora-lpa-juventud.png',
        '/images/institutional/colabora-archipielago-next.png',
        '/images/institutional/colabora-camara-comercio-sc-tenerife.png',
        '/images/institutional/colabora-camara-comercio-lanzarote.png',
        '/images/institutional/colabora-camara-comercio-la-palma.png',
        '/images/institutional/colabora-faep.png',
        '/images/institutional/colabora-arrecife-juventud.png',
        '/images/institutional/colabora-ayto-teguise.png',
        '/images/institutional/colabora-itc.png',
        '/images/institutional/colabora-erasmus-young-entrepreneurs.png',
        '/images/institutional/colabora-union-europea.png',
        '/images/institutional/colabora-juntos-al-exito.png',
    ];

    expect($images->length)->toBe(count($expectedOrder));

    $srcs = [];
    foreach ($images as $img) {
        $srcs[] = $img->getAttribute('src');
    }

    expect($srcs)->toBe($expectedOrder)
        ->and(count(array_unique($srcs)))->toBe(count($expectedOrder));
});

it('supersedes the old generic Gobierno de Canarias logo with the new islas iguales artwork, without deleting the file', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $images = $xpath->query('//section[contains(@class, "institutional-footer")]//img');
    $srcs = [];
    foreach ($images as $img) {
        $srcs[] = $img->getAttribute('src');
    }

    expect($srcs)->not->toContain('/images/institutional/colabora-gobierno-canarias.png')
        ->and($srcs)->toContain('/images/institutional/organiza-gobierno-canarias-islas-iguales.png')
        ->and(file_exists(public_path('images/institutional/colabora-gobierno-canarias.png')))->toBeTrue();
});

it('serves every institutional logo asset referenced by the footer from disk', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(homePageDocument($response));

    $images = $xpath->query('//section[contains(@class, "institutional-footer")]//img');

    foreach ($images as $img) {
        $src = $img->getAttribute('src');
        expect(file_exists(public_path(ltrim($src, '/'))))->toBeTrue("Missing asset: {$src}")
            ->and(trim($img->getAttribute('alt')))->not->toBe('');
    }
});
