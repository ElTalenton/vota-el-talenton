<div
    data-admin-dashboard
    x-data
    x-on:dashboard-manual-refresh-complete.window="$nextTick(() => $root.querySelector('[data-dashboard-refresh]')?.focus())"
    wire:poll.visible.15s="refresh"
    class="mx-auto w-full max-w-6xl space-y-8"
>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-3xl font-semibold tracking-tight text-zinc-950 dark:text-white">
            {{ $isBeta ? 'Administración de resultados · Entorno beta' : 'Administración de votación' }}
        </h1>
        <a href="{{ $isBeta ? route('admin.dashboard') : route('admin.beta') }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-blue-700 px-4 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 dark:text-blue-300 dark:hover:bg-blue-950/30">
            {{ $isBeta ? 'Volver a producción' : 'Probar resultados en beta' }}
        </a>
    </div>

    @php
        $windowLabels = [
            'upcoming' => 'Próximamente',
            'open' => 'Abierta',
            'closed' => 'Cerrada',
            'temporary_error' => 'Error temporal',
        ];
    @endphp

    <section aria-labelledby="voting-status-heading" class="space-y-3">
        <h2 id="voting-status-heading" class="text-sm font-medium text-zinc-600 dark:text-zinc-300">
            Estado de la votación
        </h2>
        <p>
            <span
                data-window-state="{{ $windowStatus }}"
                class="inline-flex rounded-full bg-blue-700 px-3 py-1 text-sm font-semibold text-white"
            >
                {{ $windowLabels[$windowStatus] ?? 'Error temporal' }}
            </span>
        </p>

        <dl class="grid gap-3 text-sm text-zinc-600 sm:grid-cols-2 dark:text-zinc-300">
            <div>
                <dt class="font-medium text-zinc-950 dark:text-white">Apertura · Hora de Canarias</dt>
                <dd data-opens-at-value>
                    @if ($dataState === 'unavailable')
                        No disponible
                    @elseif ($opensAtUtc !== null)
                        <time datetime="{{ $opensAtUtc }}" class="tabular-nums">{{ $opensAtCanary }}</time>
                    @else
                        Sin configurar
                    @endif
                </dd>
            </div>
            <div>
                <dt class="font-medium text-zinc-950 dark:text-white">Cierre · Hora de Canarias</dt>
                <dd data-closes-at-value>
                    @if ($dataState === 'unavailable')
                        No disponible
                    @elseif ($closesAtUtc !== null)
                        <time datetime="{{ $closesAtUtc }}" class="tabular-nums">{{ $closesAtCanary }}</time>
                    @else
                        Sin configurar
                    @endif
                </dd>
            </div>
        </dl>
    </section>

    <section
        data-dashboard-total
        aria-labelledby="valid-votes-heading"
        class="min-h-36 rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-700 dark:bg-zinc-900"
    >
        <h2 id="valid-votes-heading" class="text-sm font-medium text-zinc-600 dark:text-zinc-300">
            Votos válidos
        </h2>
        <p data-total-value class="mt-2 text-5xl font-semibold tabular-nums text-zinc-950 dark:text-white">
            {{ $validVotes ?? '—' }}
        </p>
    </section>

    <section aria-labelledby="votes-by-project-heading" class="space-y-3">
        <div>
            <h2 id="votes-by-project-heading" class="text-xl font-semibold text-zinc-950 dark:text-white">
                Votos válidos por candidatura
            </h2>
            @if ($dataState === 'empty')
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">Todavía no hay votos válidos.</p>
            @endif
            <p id="table-scroll-hint" class="mt-1 text-sm text-zinc-600 sm:hidden dark:text-zinc-300">
                Desliza horizontalmente para consultar todas las columnas.
            </p>
        </div>

        <div
            data-project-table-scroll
            class="overflow-x-auto rounded-xl border border-zinc-200 bg-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 dark:border-zinc-700 dark:bg-zinc-900"
            tabindex="0"
            aria-describedby="table-scroll-hint"
        >
            <table class="w-full min-w-[46rem] border-collapse text-left text-sm">
                <caption class="sr-only">Recuento y porcentaje de votos válidos por candidatura</caption>
                <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                    <tr>
                        <th scope="col" class="w-16 px-4 py-3 font-semibold">#</th>
                        <th scope="col" class="px-4 py-3 font-semibold">Candidatura</th>
                        <th scope="col" class="w-32 px-4 py-3 text-right font-semibold">Votos válidos</th>
                        <th scope="col" class="w-48 px-4 py-3 font-semibold">Porcentaje</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($projectRows as $row)
                        @php
                            $barWidth = number_format(min(1000, max(0, $row['percentage_tenths'])) / 10, 1, '.', '');
                            $percentageText = number_format($row['percentage_tenths'] / 10, 1, ',', '.').' %';
                        @endphp
                        <tr wire:key="admin-project-{{ $row['display_order'] }}">
                            <th scope="row" class="px-4 py-4 font-medium tabular-nums text-zinc-600 dark:text-zinc-300">
                                {{ $row['display_order'] }}
                            </th>
                            <td class="px-4 py-4">
                                <strong class="block font-semibold text-zinc-950 dark:text-white">{{ $row['project_name'] }}</strong>
                                <span class="mt-1 block text-zinc-600 dark:text-zinc-300">
                                    {{ $row['team_name'] }} · {{ $row['island'] }}
                                    @if (! $row['is_published'])
                                        · No publicada actualmente
                                    @endif
                                </span>
                            </td>
                            <td class="px-4 py-4 text-right font-semibold tabular-nums text-zinc-950 dark:text-white">
                                {{ $row['valid_votes'] }}
                            </td>
                            <td class="px-4 py-4">
                                <span data-percentage-text class="block font-semibold tabular-nums text-zinc-950 dark:text-white">
                                    {{ $percentageText }}
                                </span>
                                <span class="mt-2 block h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700" aria-hidden="true">
                                    <span
                                        data-percentage-bar
                                        aria-hidden="true"
                                        class="block h-full rounded-full bg-blue-700"
                                        style="width: {{ $barWidth }}%"
                                    ></span>
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section aria-labelledby="dashboard-update-heading" class="space-y-4 border-t border-zinc-200 pt-6 dark:border-zinc-700">
        <h2 id="dashboard-update-heading" class="sr-only">Actualización del dashboard</h2>

        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <dl class="grid gap-3 text-sm text-zinc-600 sm:grid-cols-2 dark:text-zinc-300">
                <div>
                    <dt class="font-medium text-zinc-950 dark:text-white">Último voto</dt>
                    <dd data-last-vote-value>
                        @if ($dataState === 'unavailable')
                            No disponible
                        @elseif ($lastVoteAtUtc !== null)
                            <time datetime="{{ $lastVoteAtUtc }}" class="tabular-nums">{{ $lastVoteAtCanary }} · Hora de Canarias</time>
                        @else
                            Sin votos todavía
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="font-medium text-zinc-950 dark:text-white">Última actualización</dt>
                    <dd data-last-updated-value>
                        @if ($dataState === 'unavailable')
                            No disponible
                        @elseif ($lastUpdatedAt !== null)
                            <time datetime="{{ $lastUpdatedAt }}" class="tabular-nums">{{ $lastUpdatedAtCanary }} · Hora de Canarias</time>
                        @else
                            Sin actualización correcta todavía
                        @endif
                    </dd>
                </div>
            </dl>

            <button
                data-dashboard-refresh
                type="button"
                wire:click="refreshManually"
                wire:loading.attr="disabled"
                wire:target="refreshManually"
                class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 disabled:cursor-wait disabled:opacity-70 sm:w-auto"
            >
                <span wire:loading.remove wire:target="refreshManually">Actualizar datos</span>
                <span wire:loading wire:target="refreshManually">Actualizando…</span>
            </button>
        </div>

        <p role="status" aria-live="polite" class="min-h-6 text-sm font-medium text-red-700 dark:text-red-300">
            @if ($refreshError !== null)
                @if ($freshness === 'stale')
                    Datos desactualizados. {{ $refreshError }}
                @else
                    {{ $refreshError }}
                @endif
            @endif
        </p>
    </section>

    <section aria-labelledby="operational-signals-heading" class="space-y-3 border-t border-zinc-200 pt-6 dark:border-zinc-700">
        <h2 id="operational-signals-heading" class="text-xl font-semibold text-zinc-950 dark:text-white">
            Señales operativas · últimas 24 h
        </h2>
        <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['Solicitudes de código', $verificationRequests, 'verification-requests'],
                ['Verificaciones fallidas', $verificationFailures, 'verification-failures'],
                ['Eventos limitados', $rateLimitedEvents, 'rate-limited-events'],
            ] as [$label, $value, $marker])
                <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                    <dt class="text-sm text-zinc-600 dark:text-zinc-300">{{ $label }}</dt>
                    <dd
                        data-{{ $marker }}-value
                        class="mt-2 font-semibold text-zinc-950 dark:text-white {{ $dataState === 'unavailable' ? 'text-sm' : 'text-2xl tabular-nums' }}"
                    >
                        {{ $dataState === 'unavailable' ? 'No disponible' : $value }}
                    </dd>
                </div>
            @endforeach
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <dt class="text-sm text-zinc-600 dark:text-zinc-300">Intentos marcados</dt>
                <dd data-flagged-events-value class="mt-2 text-sm font-semibold text-zinc-950 dark:text-white">No disponible</dd>
            </div>
        </dl>
    </section>

    @if (! $isBeta)
        <section aria-labelledby="window-configuration-heading" class="border-t border-zinc-200 pt-6 dark:border-zinc-700">
            <h2 id="window-configuration-heading" class="mb-4 text-xl font-semibold text-zinc-950 dark:text-white">
                Configuración de la ventana
            </h2>
            <livewire:admin.voting-window-form :key="'voting-window-form'" />
        </section>
    @endif

    <section data-admin-results aria-labelledby="result-management-heading" class="space-y-4 border-t border-zinc-200 pt-6 dark:border-zinc-700">
        <div>
            <h2 id="result-management-heading" class="text-xl font-semibold text-zinc-950 dark:text-white">
                Resultados publicados
            </h2>
            <p class="mt-1 max-w-3xl text-sm leading-6 text-zinc-600 dark:text-zinc-300">
                El cálculo, la publicación del resultado popular y la publicación del ganador del viaje a China son acciones separadas.
            </p>
            @if ($isBeta)
                <p class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm font-medium text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">
                    Este panel solo opera sobre el entorno beta. La previsualización usa datos de demostración y no crea resultados ni votos.
                </p>
                <a href="/beta?preview_results=1" target="_blank" rel="noopener" class="mt-3 inline-flex min-h-11 items-center justify-center rounded-lg border border-blue-700 px-4 py-2 font-semibold text-blue-700 hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 dark:text-blue-300 dark:hover:bg-blue-950/30">
                    Abrir previsualización visual
                </a>
            @endif
        </div>

        @if (! $resultSchemaAvailable)
            <p class="text-sm font-medium text-zinc-600 dark:text-zinc-300">La capa de resultados aún no está disponible.</p>
        @else
            <div class="grid gap-4 lg:grid-cols-2">
                <article class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                    <h3 class="font-semibold text-zinc-950 dark:text-white">Resultado del voto popular</h3>

                    @if ($popularResultStatus === null)
                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">Todavía no se ha calculado ningún snapshot.</p>
                        @if (! $isBeta || ($validVotes ?? 0) > 0)
                            <button type="button" wire:click="calculatePopularResult" wire:confirm="¿Calcular el resultado popular cerrado? Esta acción guarda un snapshot histórico." class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                                Calcular resultado popular
                            </button>
                        @endif
                    @else
                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">
                            Estado calculado: <strong class="text-zinc-950 dark:text-white">{{ ['decided' => 'Decidido', 'tied' => 'Empate', 'empty' => 'Sin votos'][$popularResultStatus] ?? 'No disponible' }}</strong>.
                        </p>
                        @if ($popularWinnerName !== null)
                            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">Ganador técnico: {{ $popularWinnerName }} · {{ $popularWinnerTeam }} · {{ $popularWinnerIsland }}</p>
                        @endif

                        @if ($popularResultPublished)
                            <p class="mt-2 text-sm font-medium text-green-700 dark:text-green-300">Publicado{{ $popularPublishedAtCanary !== null ? ' · '.$popularPublishedAtCanary.' · Hora de Canarias' : '' }}</p>
                            <button type="button" wire:click="unpublishPopularResult" wire:confirm="¿Despublicar el resultado del voto popular? El snapshot histórico se conservará." class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg border border-red-700 px-4 py-2 font-semibold text-red-700 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700 dark:text-red-300 dark:hover:bg-red-950/30">
                                Despublicar resultado popular
                            </button>
                        @elseif ($popularResultStatus === 'decided')
                            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">No publicado{{ $popularUnpublishedAtCanary !== null ? ' · última despublicación '.$popularUnpublishedAtCanary.' · Hora de Canarias' : '' }}.</p>
                            <button type="button" wire:click="publishPopularResult" wire:confirm="¿Publicar la distribución completa y el ganador del voto popular?" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                                Publicar resultado popular
                            </button>
                        @else
                            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">Este estado no permite publicar un ganador.</p>
                        @endif
                    @endif
                </article>

                <article class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                    <h3 class="font-semibold text-zinc-950 dark:text-white">Ganador del viaje a China</h3>

                    @if (! $finalResultSchemaAvailable)
                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">La capa del ganador del viaje a China aún no está disponible.</p>
                    @elseif ($finalWinnerName !== null)
                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ $finalWinnerName }} · {{ $finalWinnerTeam }} · {{ $finalWinnerIsland }}</p>
                        @if ($finalResultPublished)
                            <p class="mt-2 text-sm font-medium text-green-700 dark:text-green-300">Publicado{{ $finalPublishedAtCanary !== null ? ' · '.$finalPublishedAtCanary.' · Hora de Canarias' : '' }}</p>
                            <button type="button" wire:click="unpublishFinalWinner" wire:confirm="¿Despublicar el ganador del viaje a China? El registro histórico se conservará." class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg border border-red-700 px-4 py-2 font-semibold text-red-700 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700 dark:text-red-300 dark:hover:bg-red-950/30">
                                Despublicar ganador del viaje
                            </button>
                        @else
                            <button type="button" wire:click="publishFinalWinner" wire:confirm="¿Volver a publicar el ganador del viaje a China registrado?" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                                Volver a publicar ganador del viaje
                            </button>
                        @endif
                    @else
                        <label for="final-winner-project" class="mt-3 block text-sm font-medium text-zinc-950 dark:text-white">Candidatura ganadora del viaje a China</label>
                        <select id="final-winner-project" wire:model="finalWinnerProjectId" class="mt-1 block min-h-11 w-full rounded-lg border-zinc-300 text-zinc-950 focus:border-blue-700 focus:ring-blue-700 dark:border-zinc-700 dark:bg-zinc-950 dark:text-white">
                            <option value="">Selecciona una candidatura</option>
                            @foreach ($finalWinnerOptions as $option)
                                <option value="{{ $option['id'] }}">{{ $option['project_name'] }}</option>
                            @endforeach
                        </select>
                        @error('finalWinnerProjectId') <p class="mt-2 text-sm font-medium text-red-700 dark:text-red-300">{{ $message }}</p> @enderror
                        <button type="button" wire:click="publishFinalWinner" wire:confirm="¿Publicar el ganador del viaje a China seleccionado? Esta identidad quedará registrada históricamente." class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                            Publicar ganador del viaje a China
                        </button>
                    @endif
                </article>
            </div>
        @endif

        <p role="status" aria-live="polite" class="min-h-6 text-sm font-medium text-green-700 dark:text-green-300">{{ $resultStatusMessage }}</p>
        <p role="alert" class="min-h-6 text-sm font-medium text-red-700 dark:text-red-300">{{ $resultError }}</p>
    </section>

    @if (! $isBeta)
    <section aria-labelledby="aggregate-export-heading" class="space-y-3 border-t border-zinc-200 pt-6 dark:border-zinc-700">
        <h2 id="aggregate-export-heading" class="text-xl font-semibold text-zinc-950 dark:text-white">
            Exportación agregada
        </h2>
        <p class="max-w-3xl text-sm leading-6 text-zinc-600 dark:text-zinc-300">
            Descarga un CSV con candidatura, recuento, porcentaje, total y hora de exportación. No incluye correos ni identificadores de votantes o red.
        </p>
        <form method="POST" action="{{ route('admin.votes.export') }}">
            @csrf
            <button
                type="submit"
                class="inline-flex min-h-11 items-center justify-center rounded-lg border border-blue-700 px-5 py-2.5 font-semibold text-blue-700 hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 dark:text-blue-300 dark:hover:bg-blue-950/30"
            >
                Descargar CSV agregado
            </button>
        </form>
    </section>

    <section aria-labelledby="registrations-heading" class="space-y-3 border-t border-zinc-200 pt-6 dark:border-zinc-700">
        <h2 id="registrations-heading" class="text-xl font-semibold text-zinc-950 dark:text-white">
            Inscripciones
        </h2>
        <p class="max-w-3xl text-sm leading-6 text-zinc-600 dark:text-zinc-300">
            Gestiona por separado las personas registradas para asistir a la Final.
        </p>
        <a
            href="{{ route('admin.registrations') }}"
            wire:navigate
            class="inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700"
        >
            Ver inscripciones
        </a>
    </section>
    @endif
</div>
