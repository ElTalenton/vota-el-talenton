<?php

use Illuminate\Testing\TestResponse;

function legalPageDocument(TestResponse $response): DOMDocument
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

    return $document;
}

it('serves the legal notice, privacy policy, and cookies policy from the public shell', function (string $url, string $title) {
    $response = $this->get($url)->assertOk();
    $xpath = new DOMXPath(legalPageDocument($response));

    expect(trim($xpath->evaluate('string(//main//h1)')))->toBe($title)
        ->and($xpath->query('//body/header')->length)->toBe(1)
        ->and($xpath->query('//body/footer')->length)->toBe(1);
})->with([
    ['/aviso-legal', 'Aviso legal'],
    ['/politica-privacidad', 'Política de privacidad'],
    ['/politica-cookies', 'Política de cookies'],
]);

it('connects every legal page with the other public legal notices', function (string $url) {
    $xpath = new DOMXPath(legalPageDocument($this->get($url)->assertOk()));

    expect($xpath->query(sprintf('//a[@href="%s" and normalize-space()="Aviso legal"]', route('legal.notice')))->length)->toBeGreaterThan(0)
        ->and($xpath->query(sprintf('//a[@href="%s" and normalize-space()="Política de privacidad"]', route('legal.privacy')))->length)->toBeGreaterThan(0)
        ->and($xpath->query(sprintf('//a[@href="%s" and normalize-space()="Política de cookies"]', route('legal.cookies')))->length)->toBeGreaterThan(0);
})->with(['/aviso-legal', '/politica-privacidad', '/politica-cookies']);

it('renders public legal navigation and a reopenable consent control in the footer', function () {
    $xpath = new DOMXPath(legalPageDocument($this->get('/')->assertOk()));

    expect($xpath->query(sprintf('//footer//a[@href="%s" and normalize-space()="Aviso legal"]', route('legal.notice')))->length)->toBe(1)
        ->and($xpath->query(sprintf('//footer//a[@href="%s" and normalize-space()="Privacidad"]', route('legal.privacy')))->length)->toBe(1)
        ->and($xpath->query(sprintf('//footer//a[@href="%s" and normalize-space()="Cookies"]', route('legal.cookies')))->length)->toBe(1)
        ->and($xpath->query('//footer//*[@data-cookie-open and normalize-space()="Configurar cookies"]')->length)->toBe(1)
        ->and($xpath->query('//footer//a[@href="https://eltalenton.com" and normalize-space()="eltalenton.com"]')->length)->toBe(1);
});

it('renders an accessible consent dialog without storing personal data in its markup', function () {
    $response = $this->get('/')->assertOk();
    $xpath = new DOMXPath(legalPageDocument($response));

    expect($xpath->query('//*[@data-cookie-consent and @role="dialog" and @aria-modal="true" and @aria-labelledby="cookie-consent-title"]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-cookie-consent]//*[@id="cookie-consent-title" and normalize-space()="Gestionar consentimiento"]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-cookie-consent-action="accept" and normalize-space()="Aceptar"]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-cookie-consent-action="deny" and normalize-space()="Denegar"]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-cookie-consent-action="preferences" and normalize-space()="Ver preferencias"]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-cookie-consent]//*[contains(normalize-space(), "Necesarias") and contains(normalize-space(), "Siempre activas")]')->length)->toBeGreaterThan(0)
        ->and($response->getContent())->toContain('talenton_cookie_consent_v1')
        ->and($response->getContent())->not->toContain('lcc_cookie_consent_v1');
});
