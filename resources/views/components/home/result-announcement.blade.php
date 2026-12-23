@props(['result', 'beta' => false])

@php
    $projectUrl = static fn (string $slug): string => ($beta ? '/beta' : '').\App\Support\PublicProjectUrl::detail($slug);
    $popularWinnerEntry = collect($result->popularEntries)->first(
        static fn (\App\Voting\Results\PublicPopularResultEntry $entry): bool => $entry->isWinner,
    );
@endphp

@if ($result->hasPopularWinner() || $result->hasFinalWinner())
    <div class="public-results" data-public-results>
        @if ($result->isPreview)
            <p class="public-results__preview-label">PREVISUALIZACIÓN BETA · DATOS DE DEMOSTRACIÓN</p>
        @endif

        @if ($result->hasPopularWinner())
            <section class="public-results__popular" data-public-result-state="popular" aria-labelledby="popular-result-title">
                <div class="home-section-inner">
                    <header class="public-results__heading" data-home-reveal>
                        <p class="home-eyebrow home-eyebrow--warm">El Talentón Junior 2026</p>
                        <h2 id="popular-result-title">Resultado del voto popular</h2>
                        <p>Distribución completa de las nueve candidaturas, de mayor a menor porcentaje de voto válido.</p>
                    </header>

                    <ol class="public-results__ranking" aria-label="Clasificación completa del voto popular">
                        @foreach ($result->popularEntries as $entry)
                            @php
                                $percentageText = number_format($entry->shareTenths / 10, 1, ',', '.').' %';
                                $percentageWidth = number_format(min(1000, max(0, $entry->shareTenths)) / 10, 1, '.', '');
                                $delay = min(320, ($entry->position - 1) * 40);
                            @endphp
                            <li
                                class="public-results__row {{ $entry->isWinner ? 'public-results__row--winner' : '' }}"
                                data-home-reveal
                                style="--home-reveal-delay: {{ $delay }}ms"
                            >
                                <span class="public-results__position" aria-label="Posición {{ $entry->position }}">{{ str_pad((string) $entry->position, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="public-results__thumbnail">
                                    @if ($entry->imageUrl !== null)
                                        <img src="{{ $entry->imageUrl }}" alt="Imagen del proyecto {{ $entry->projectName }}" loading="lazy" decoding="async">
                                    @else
                                        <span class="public-results__thumbnail-fallback" aria-hidden="true">{{ mb_substr($entry->projectName, 0, 1) }}</span>
                                    @endif
                                </span>
                                <span class="public-results__identity">
                                    <span class="public-results__team">{{ $entry->teamName }}</span>
                                    <strong>{{ $entry->projectName }}</strong>
                                    <span class="public-results__island">{{ $entry->island }}</span>
                                </span>
                                <span class="public-results__measure">
                                    <strong class="public-results__percentage">{{ $percentageText }}</strong>
                                    <span class="public-results__bar" aria-hidden="true">
                                        <span class="public-results__bar-fill" style="--result-share: {{ $percentageWidth }}%"></span>
                                    </span>
                                </span>
                            </li>
                        @endforeach
                    </ol>
                </div>

                @if ($popularWinnerEntry instanceof \App\Voting\Results\PublicPopularResultEntry)
                    <div class="public-results__popular-winner">
                        <div class="home-section-inner public-results__popular-winner-inner" data-home-reveal>
                            <div class="public-results__winner-copy">
                                <p class="public-results__winner-kicker">Ganador del voto popular</p>
                                <h3>{{ $result->popularWinner->projectName }}</h3>
                                <p>{{ $result->popularWinner->teamName }} · {{ $result->popularWinner->island }}</p>
                                <div class="public-results__winner-numbers">
                                    <strong>{{ number_format($popularWinnerEntry->shareTenths / 10, 1, ',', '.') }} %</strong>
                                    <span>Puntuación del voto popular: {{ number_format(($result->popularWinnerScoreHundredths ?? 0) / 100, 2, ',', '.') }} puntos sobre 30</span>
                                </div>
                                <p class="public-results__winner-note">El proyecto más votado obtiene la puntuación máxima del voto popular. Este apartado representa 30 puntos de la valoración final.</p>
                                <p class="public-results__formula">Puntuación popular = (votos del proyecto ÷ votos del proyecto más votado) × 30</p>
                                <a class="home-button home-button--warm" href="{{ $projectUrl($result->popularWinner->slug) }}">Conocer el proyecto</a>
                            </div>

                            <div @class([
                                'public-results__winner-media',
                                'public-results__winner-media--image' => $result->popularWinner->imageUrl !== null,
                            ])>
                                @if ($result->popularWinner->imageUrl !== null)
                                    <img src="{{ $result->popularWinner->imageUrl }}" alt="Imagen del proyecto ganador del voto popular: {{ $result->popularWinner->projectName }}" loading="lazy" decoding="async">
                                @else
                                    <span class="public-results__winner-media-fallback" aria-hidden="true">{{ mb_substr($result->popularWinner->projectName, 0, 1) }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                @endif
            </section>
        @endif

        @if ($result->hasFinalWinner())
            <section class="public-results__china" data-public-result-state="final" aria-labelledby="china-winner-title">
                <div class="home-section-inner public-results__china-inner" data-home-reveal>
                    <div class="public-results__china-copy">
                        <p class="public-results__china-kicker">El Talentón Junior 2026</p>
                        <h2 id="china-winner-title">Ganador del viaje a China</h2>
                        <p class="public-results__china-lead">El proyecto elegido por el jurado viajará a China como ganador de El Talentón Junior 2026.</p>
                        <p class="public-results__china-island">{{ $result->finalWinner->island }}</p>
                        <h3>{{ $result->finalWinner->projectName }}</h3>
                        <p class="public-results__china-team">{{ $result->finalWinner->teamName }}</p>
                        <a class="home-button home-button--warm" href="{{ $projectUrl($result->finalWinner->slug) }}">Conocer el proyecto</a>
                    </div>

                    <div @class([
                        'public-results__china-media',
                        'public-results__china-media--image' => $result->finalWinner->imageUrl !== null,
                    ])>
                        @if ($result->finalWinner->imageUrl !== null)
                            <img src="{{ $result->finalWinner->imageUrl }}" alt="Imagen del proyecto ganador del viaje a China: {{ $result->finalWinner->projectName }}" loading="lazy" decoding="async">
                        @else
                            <span class="public-results__winner-media-fallback" aria-hidden="true">{{ mb_substr($result->finalWinner->projectName, 0, 1) }}</span>
                        @endif
                    </div>
                </div>
            </section>
        @endif
    </div>
@endif
