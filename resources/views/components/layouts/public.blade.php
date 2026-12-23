@props([
    'title' => null,
    'description' => 'Voto popular de El Talentón 2026.',
    'footerConnected' => false,
    'showInstitutionalFooter' => false,
    'beta' => false,
    'voteAction' => [
        'href' => '/votar',
        'statusLabel' => 'Votación disponible',
        'linksToProjectVote' => true,
    ],
])

<!DOCTYPE html>
<html lang="es" style="color-scheme: only light">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="{{ $description }}">
        {{-- "light" alone is treated as a preference and some Android
        browsers (Samsung Internet, WebView "force dark") still
        algorithmically re-theme the page, turning the brand's orange
        into a muddy maroon and the blue logo invisible against a dark
        header. "only light" is the strict, unambiguous opt-out this
        light-only design needs — reinforced on <html> itself above,
        not just this meta tag. --}}
        <meta name="color-scheme" content="only light">
        <meta name="theme-color" content="#144e8d">
        @if ($beta || (app()->isLocal() && config('app.demo_fixture')))
            <meta name="robots" content="noindex, noarchive, nofollow">
        @endif

        <title>{{ filled($title) ? $title : 'El Talentón 2026' }}</title>

        {{-- See resources/views/partials/head.blade.php for why these carry
        a ?v= cache-buster. --}}
        <link rel="icon" href="/favicon.ico?v=2" sizes="any">
        <link rel="icon" href="/favicon.svg?v=2" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png?v=2">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="public-page">
        <a class="skip-link" href="#contenido-principal">Saltar al contenido principal</a>

        @if ($beta)
            <div class="beta-environment-banner" role="status">ENTORNO BETA · LOS VOTOS NO TIENEN VALIDEZ</div>
        @endif
        @if (app()->isLocal() && config('app.demo_fixture'))
            <div class="beta-environment-banner" role="status">DEMOSTRACIÓN PRIVADA · RESULTADOS FICTICIOS</div>
        @endif

        <x-public-header :beta="$beta" />

        <main id="contenido-principal" tabindex="-1">
            {{ $slot }}
        </main>

        <x-public-footer :connected="$footerConnected" :show-cookie-settings="! $beta" />

        @unless ($beta)
            <x-cookie-consent />
        @endunless

        @if ($showInstitutionalFooter)
            <x-home.institutional-footer />
        @endif
    </body>
</html>
