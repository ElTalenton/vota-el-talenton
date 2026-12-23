@props(['connected' => false, 'showCookieSettings' => true])

<footer @class(['public-footer', 'public-footer--connected' => $connected])>
    <div class="public-footer__inner">
        <div class="public-footer__brand">
            <img src="/images/brand/logo-blanco.png" alt="El Talentón" width="500" height="103">
        </div>

        <nav class="public-footer__links" aria-label="Información legal">
            <a class="public-footer__link" href="{{ route('legal.notice') }}">Aviso legal</a>
            <a class="public-footer__link" href="{{ route('legal.privacy') }}">Privacidad</a>
            <a class="public-footer__link" href="{{ route('legal.cookies') }}">Cookies</a>
            @if ($showCookieSettings)
                <button class="public-footer__link public-footer__cookie-settings" type="button" data-cookie-open>Configurar cookies</button>
            @endif
            <a class="public-footer__link" href="https://eltalenton.com">eltalenton.com</a>
        </nav>
    </div>
</footer>
