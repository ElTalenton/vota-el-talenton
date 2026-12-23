@props([
    'voteAction',
    'showVoteAction' => true,
])

@if ($showVoteAction)
<section id="votar" class="home-final-cta" aria-labelledby="votar-titulo">
    <svg class="home-final-cta__curve" data-chapter-curve viewBox="0 0 1440 130" preserveAspectRatio="none" aria-hidden="true">
        <path d="M0,0 L1440,0 L1440,46 C1210,96 980,14 700,52 C440,87 220,120 0,74 Z" fill="#FFFFFF" />
    </svg>
    <span class="home-final-cta__blob" aria-hidden="true"></span>

    <div class="home-section-inner home-final-cta__inner" data-home-reveal>
        <div class="home-final-cta__content">
            <p class="home-eyebrow">Un voto por correo verificado con controles adicionales</p>
            <h2 id="votar-titulo">¿Ya tienes tu favorito?</h2>
            <p>Elige la candidatura y verifica tu correo. El proceso no requiere crear una cuenta ni contraseña.</p>
        </div>

        <a class="home-button home-button--warm home-button--large home-final-cta__action" href="{{ $voteAction['href'] }}" aria-label="Ir a votar — {{ $voteAction['statusLabel'] }}">
            Ir a votar
            <span aria-hidden="true">→</span>
        </a>
    </div>
</section>
@endif
