<div data-admin-dashboard data-admin-results-archive class="mx-auto w-full max-w-6xl space-y-8">
    <div>
        <h1 class="text-3xl font-semibold tracking-tight text-zinc-950 dark:text-white">Resultados oficiales · Archivo de solo lectura</h1>
        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">
            Se muestran los totales del resultado publicado. El archivo no conserva votos individuales ni métricas de verificación.
        </p>
    </div>

    @if ($validVotes === null)
        <p role="status" class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            {{ $refreshError ?? 'No hay un resultado oficial disponible para el archivo.' }}
        </p>
    @else
        <section data-dashboard-total aria-labelledby="archive-total" class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <h2 id="archive-total" class="text-sm font-medium text-zinc-600 dark:text-zinc-300">Votos válidos oficiales</h2>
            <p data-total-value class="mt-2 text-5xl font-semibold tabular-nums text-zinc-950 dark:text-white">{{ $validVotes }}</p>
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">
                Votación cerrada
                @if ($closesAtUtc !== null)
                    · <time datetime="{{ $closesAtUtc }}">{{ $closesAtCanary }} · Hora de Canarias</time>
                @endif
            </p>
            @if ($popularPublishedAtCanary !== null)
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">Resultado publicado: {{ $popularPublishedAtCanary }} · Hora de Canarias</p>
            @endif
        </section>

        <section aria-labelledby="archive-projects" class="space-y-3">
            <h2 id="archive-projects" class="text-xl font-semibold text-zinc-950 dark:text-white">Votos válidos por candidatura</h2>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700" tabindex="0" aria-labelledby="archive-projects">
                <table class="w-full min-w-[46rem] border-collapse text-left text-sm">
                    <thead class="border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800">
                        <tr>
                            <th scope="col" class="w-16 px-4 py-3">#</th>
                            <th scope="col" class="px-4 py-3">Candidatura</th>
                            <th scope="col" class="px-4 py-3 text-right">Votos válidos</th>
                            <th scope="col" class="px-4 py-3 text-right">Porcentaje</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($projectRows as $row)
                            <tr wire:key="archive-project-{{ $row['display_order'] }}">
                                <th scope="row" class="px-4 py-4 tabular-nums">{{ $row['display_order'] }}</th>
                                <td class="px-4 py-4">
                                    <strong class="block">{{ $row['project_name'] }}</strong>
                                    <span class="mt-1 block text-zinc-600 dark:text-zinc-300">{{ $row['team_name'] }} · {{ $row['island'] }}</span>
                                </td>
                                <td class="px-4 py-4 text-right tabular-nums">{{ $row['valid_votes'] }}</td>
                                <td class="px-4 py-4 text-right tabular-nums">{{ number_format($row['percentage_tenths'] / 10, 1, ',', '.') }} %</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        @if ($finalWinnerName !== null)
            <section aria-labelledby="archive-final-winner" class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
                <h2 id="archive-final-winner" class="text-xl font-semibold text-zinc-950 dark:text-white">Ganador del viaje a China</h2>
                <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ $finalWinnerName }} · {{ $finalWinnerTeam }} · {{ $finalWinnerIsland }}</p>
            </section>
        @endif

        <section aria-labelledby="archive-export" class="space-y-3 border-t border-zinc-200 pt-6 dark:border-zinc-700">
            <h2 id="archive-export" class="text-xl font-semibold text-zinc-950 dark:text-white">Exportación del resultado oficial</h2>
            <p class="text-sm text-zinc-600 dark:text-zinc-300">El CSV solo contiene candidaturas, recuentos, porcentajes y el total oficial. No incluye datos de votantes.</p>
            <form method="POST" action="{{ route('admin.votes.export') }}">
                @csrf
                <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-blue-700 px-5 py-2.5 font-semibold text-blue-700 dark:text-blue-300">
                    Descargar CSV agregado
                </button>
            </form>
        </section>
    @endif
</div>
