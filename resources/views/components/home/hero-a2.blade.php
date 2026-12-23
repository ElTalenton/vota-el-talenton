@props(['beta' => false])

<section class="home-hero-a2" aria-labelledby="home-hero-title">
    <span class="home-hero-a2__blob" aria-hidden="true"></span>

    <div class="home-section-inner home-hero-a2__inner">
        <div class="home-hero-a2__content">
            <p class="home-eyebrow" data-home-reveal data-home-delay="0">El Talentón 2026</p>
            <h1 id="home-hero-title" data-home-reveal data-home-delay="90">Vive la Gran Final Regional de El Talentón</h1>
            <p class="home-hero-a2__lead" data-home-reveal data-home-delay="160">
                @if ($beta)
                    <strong>Entorno de ensayo protegido.</strong> Los votos de esta pantalla no tienen validez para el evento.
                @elseif (config('app.vota_archive_closed'))
                    <strong>La final regional ya se celebró.</strong> Conoce los proyectos finalistas y descubre el talento de nuestros jóvenes.
                @else
                    <strong>Reserva tu plaza y acompáñanos en esta gran final.</strong> Conoce los proyectos finalistas, descubre el talento de nuestros jóvenes y disfruta en directo de sus presentaciones.
                @endif
            </p>

            <div class="home-hero-a2__actions" data-home-reveal data-home-delay="220">
                @if (! $beta && ! config('app.vota_archive_closed'))
                    <a class="home-button home-button--warm home-button--large" href="#inscripcion">Reservar plaza</a>
                @endif
                <a class="home-button home-button--outline home-button--large" href="#proyectos">Ver los nueve proyectos</a>
            </div>

            <p class="home-note" data-home-reveal data-home-delay="280">
                <span aria-hidden="true">📍</span>
                <span><strong>12 de septiembre · Teatro Circo de Marte · La Palma</strong></span>
            </p>
            <p class="home-note" data-home-reveal data-home-delay="320">
                <span aria-hidden="true">🕔</span>
                <span><strong>17:00–20:00 h · Entrada gratuita</strong></span>
            </p>
        </div>

        <figure class="home-hero-a2__poster" data-home-reveal data-home-delay="140">
            <div class="home-hero-a2__poster-frame">
                {{-- Cloudflare edges this asset for hours regardless of origin
                headers; use a fresh filename whenever the poster changes so
                visitors don't keep seeing a stale cached copy. --}}
                <img src="/images/brand/cartel-final-regional-2026-final.webp" alt="Cartel oficial El Talentón Hackathon 2026" width="819" height="1024">
            </div>
            <figcaption class="home-hero-a2__poster-plaque">Cartel oficial 2026</figcaption>
        </figure>
    </div>

    <svg class="home-hero-a2__curve" data-chapter-curve viewBox="0 0 1440 130" preserveAspectRatio="none" aria-hidden="true">
        <path d="M0,74 C240,140 470,6 742,44 C990,79 1216,124 1440,70 L1440,130 L0,130 Z" fill="#FFE3C2" />
    </svg>
</section>
