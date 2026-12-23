@props(['eyebrow' => 'Información legal', 'title'])

<article class="legal-page">
    <header class="legal-page__heading">
        <p class="legal-page__eyebrow">{{ $eyebrow }}</p>
        <h1>{{ $title }}</h1>
    </header>

    <div class="legal-page__content">
        {{ $slot }}
    </div>

    <nav class="legal-page__links" aria-label="Información legal relacionada">
        <a href="{{ route('legal.notice') }}">Aviso legal</a>
        <a href="{{ route('legal.privacy') }}">Política de privacidad</a>
        <a href="{{ route('legal.cookies') }}">Política de cookies</a>
        <button type="button" data-cookie-open>Configurar cookies</button>
    </nav>
</article>
