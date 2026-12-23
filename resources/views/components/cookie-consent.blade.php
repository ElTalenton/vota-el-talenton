<section
    class="cookie-consent"
    data-cookie-consent
    data-cookie-consent-key="talenton_cookie_consent_v1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="cookie-consent-title"
    aria-describedby="cookie-consent-description"
    hidden
>
    <div class="cookie-consent__backdrop" data-cookie-close></div>

    <div class="cookie-consent__panel" role="document">
        <button class="cookie-consent__close" type="button" data-cookie-close aria-label="Cerrar preferencias de cookies">×</button>

        <div class="cookie-consent__intro" data-cookie-consent-intro>
            <p class="cookie-consent__eyebrow">Tu privacidad</p>
            <h2 id="cookie-consent-title">Gestionar consentimiento</h2>
            <p id="cookie-consent-description">Usamos cookies técnicas para que la web y sus formularios funcionen. El contenido externo de YouTube solo se carga si lo permites.</p>

            <div class="cookie-consent__actions">
                <button class="cookie-consent__button cookie-consent__button--accept" type="button" data-cookie-consent-action="accept">Aceptar</button>
                <button class="cookie-consent__button cookie-consent__button--deny" type="button" data-cookie-consent-action="deny">Denegar</button>
                <button class="cookie-consent__button cookie-consent__button--preferences" type="button" data-cookie-consent-action="preferences">Ver preferencias</button>
            </div>
        </div>

        <div class="cookie-consent__preferences" data-cookie-consent-preferences hidden>
            <p class="cookie-consent__eyebrow">Preferencias</p>
            <h2>Elige el contenido opcional</h2>

            <section class="cookie-consent__category" aria-labelledby="cookie-necessary-title">
                <div>
                    <h3 id="cookie-necessary-title">Necesarias</h3>
                    <p>Sesión, seguridad y funcionamiento de los formularios.</p>
                </div>
                <span>Siempre activas</span>
            </section>

            <label class="cookie-consent__category cookie-consent__category--toggle" for="cookie-external-media">
                <span>
                    <strong>Contenido externo</strong>
                    <small>Vídeos de YouTube en las fichas de candidatura.</small>
                </span>
                <input id="cookie-external-media" type="checkbox" data-cookie-external-media>
            </label>

            <section class="cookie-consent__category" aria-labelledby="cookie-analytics-title">
                <div>
                    <h3 id="cookie-analytics-title">Analítica</h3>
                    <p>No utilizada.</p>
                </div>
            </section>

            <section class="cookie-consent__category" aria-labelledby="cookie-marketing-title">
                <div>
                    <h3 id="cookie-marketing-title">Marketing</h3>
                    <p>No utilizado.</p>
                </div>
            </section>

            <div class="cookie-consent__actions">
                <button class="cookie-consent__button cookie-consent__button--preferences" type="button" data-cookie-consent-action="back">Volver</button>
                <button class="cookie-consent__button cookie-consent__button--accept" type="button" data-cookie-consent-action="save">Guardar preferencias</button>
            </div>
        </div>

        <nav class="cookie-consent__legal" aria-label="Información legal del consentimiento">
            <a href="{{ route('legal.cookies') }}">Política de Cookies</a>
            <a href="{{ route('legal.privacy') }}">Política de Privacidad</a>
            <a href="{{ route('legal.notice') }}">Aviso Legal</a>
        </nav>
    </div>
</section>
