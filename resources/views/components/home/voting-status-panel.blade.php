@props([
    'statusKey',
    'status',
    'countdown' => null,
])

<div id="estado-votacion" class="home-status-a2__card">
    <span class="home-status-a2__chip home-status-a2__chip--{{ $statusKey }}">
        <span class="home-status-a2__glyph" aria-hidden="true">{{ $status['glyph'] }}</span>
        {{ $status['chip'] }}
    </span>
    <h2 id="estado-votacion-titulo">{{ $status['title'] }}</h2>
    <p>{{ $status['text'] }}</p>

    @if ($countdown !== null)
        <div
            class="home-countdown"
            data-countdown
            data-countdown-opens-at="{{ $countdown['opensAtUtc'] }}"
            role="timer"
            aria-live="off"
        >
            <p class="home-countdown__label">La votación abre en</p>
            <dl class="home-countdown__units">
                <div class="home-countdown__unit">
                    <dt>Días</dt>
                    <dd data-countdown-days class="tabular-nums">{{ $countdown['days'] }}</dd>
                </div>
                <div class="home-countdown__unit">
                    <dt>Horas</dt>
                    <dd data-countdown-hours class="tabular-nums">{{ str_pad((string) $countdown['hours'], 2, '0', STR_PAD_LEFT) }}</dd>
                </div>
                <div class="home-countdown__unit">
                    <dt>Minutos</dt>
                    <dd data-countdown-minutes class="tabular-nums">{{ str_pad((string) $countdown['minutes'], 2, '0', STR_PAD_LEFT) }}</dd>
                </div>
                <div class="home-countdown__unit">
                    <dt>Segundos</dt>
                    <dd data-countdown-seconds class="tabular-nums">{{ str_pad((string) $countdown['seconds'], 2, '0', STR_PAD_LEFT) }}</dd>
                </div>
            </dl>
            <p class="home-countdown__note">
                El voto se activa automáticamente en el servidor a esta hora. Esta cuenta atrás es orientativa.
            </p>
        </div>

        @unless (config('app.vota_archive_closed'))
            <a class="home-button home-button--warm home-status-a2__cta" href="#inscripcion">Reserva tu plaza y no te pierdas la gran final</a>
        @endunless
    @endif
</div>
