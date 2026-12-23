<?php

use App\Models\User;
use Illuminate\Support\HtmlString;
use Illuminate\Testing\TestResponse;

function loginPageDocument(TestResponse $response): DOMDocument
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

    return $document;
}

it('renders the public document in Spanish regardless of the application locale', function () {
    config()->set('app.locale', 'en');

    $this->get('/')
        ->assertOk()
        ->assertSee('<html lang="es" style="color-scheme: only light">', escape: false);
});

it('isolates the only-light color scheme to the public layout and leaves admin dark mode intact', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertSee('<html lang="es" class="dark">', escape: false)
        ->assertSee('<meta name="color-scheme" content="light dark">', escape: false)
        ->assertDontSee('color-scheme: only light', false);
});

it('renders the login document in Spanish regardless of the application locale', function () {
    config()->set('app.locale', 'en');

    $this->get('/login')
        ->assertOk()
        ->assertSee('<html lang="es"', escape: false);
});

it('renders the private admin document in Spanish regardless of the application locale', function () {
    config()->set('app.locale', 'en');
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertSee('<html lang="es"', escape: false);
});

it('renders every alternate private layout in Spanish regardless of the application locale', function (string $layout, bool $requiresAuthentication) {
    config()->set('app.locale', 'en');

    if ($requiresAuthentication) {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    $html = view($layout, [
        'slot' => new HtmlString('<main>Contenido privado</main>'),
    ])->render();

    expect($html)->toContain('<html lang="es"');
})->with([
    'auth card' => ['layouts.auth.card', false],
    'auth split' => ['layouts.auth.split', false],
    'app header' => ['layouts.app.header', true],
]);

it('marks the login document as private for search engines', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex, nofollow">', escape: false);
});

it('identifies the login as private El Talentón access in Spanish', function () {
    config()->set('app.name', 'Laravel');

    $response = $this->get('/login')->assertOk();
    $xpath = new DOMXPath(loginPageDocument($response));

    expect(trim($xpath->evaluate('string(//head/title)')))->toBe('Acceso privado | El Talentón 2026')
        ->and($xpath->query('//main[@id="contenido-principal"]//h1[normalize-space()="Acceso privado"]')->length)->toBe(1)
        ->and($xpath->query('//a[@aria-label="El Talentón 2026, inicio"]//img[@src="/images/brand/logo-blanco.png" and @alt="El Talentón"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@data-flux-label and normalize-space()="Correo electrónico"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@data-flux-label and normalize-space()="Contraseña"]')->length)->toBeGreaterThanOrEqual(1);

    $response->assertDontSee('Laravel');
});

it('starts login keyboard navigation at a skip link without stealing focus', function () {
    $xpath = new DOMXPath(loginPageDocument($this->get('/login')->assertOk()));

    expect($xpath->query('//body/*[1][self::a and @href="#contenido-principal" and normalize-space()="Saltar al contenido principal"]')->length)->toBe(1)
        ->and($xpath->query('//main[@id="contenido-principal" and @tabindex="-1"]')->length)->toBe(1)
        ->and($xpath->query('//body//*[self::a[@href] or self::button or self::input[not(@type="hidden")] or self::select or self::textarea][1][self::a and @href="#contenido-principal"]')->length)->toBe(1)
        ->and($xpath->query('//input[@autofocus]')->length)->toBe(0);
});

it('marks the authenticated admin document as private for search engines', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex, nofollow">', escape: false);
});

it('keeps public documents indexable by default', function () {
    $this->get('/')
        ->assertOk()
        ->assertDontSee('<meta name="robots" content="noindex, nofollow">', escape: false);
});
