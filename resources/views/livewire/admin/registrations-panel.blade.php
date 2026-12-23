<div class="space-y-6" data-registrations-panel>
    <div>
        <h2 class="text-2xl font-semibold text-zinc-950 dark:text-white">Inscripciones a la Final</h2>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">
            Personas registradas para asistir a la Final de El Talentón.
        </p>
    </div>

    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <dt class="text-sm text-zinc-600 dark:text-zinc-300">Total inscritos</dt>
            <dd data-registrations-total-count class="mt-2 text-2xl font-semibold text-zinc-950 dark:text-white">{{ $totalRegistrations }}</dd>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <dt class="text-sm text-zinc-600 dark:text-zinc-300">Última inscripción</dt>
            <dd data-registrations-last-at class="mt-2 text-sm font-semibold text-zinc-950 dark:text-white">
                @if ($lastRegistrationAt)
                    {{ $lastRegistrationAt->setTimezone('Atlantic/Canary')->translatedFormat('d/m/Y · H:i') }}
                @else
                    Todavía no hay inscripciones.
                @endif
            </dd>
        </div>
    </dl>

    <div class="flex flex-wrap items-end justify-between gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
        <div>
            <p class="text-sm text-zinc-600 dark:text-zinc-300">
                Resultados: <span data-registrations-total>{{ $registrations->count() }}</span>
            </p>
        </div>

        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="registrations-search" class="block text-sm font-medium text-zinc-600 dark:text-zinc-300">
                    Buscar
                </label>
                <input
                    id="registrations-search"
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Nombre, correo o teléfono"
                    class="mt-1 min-h-11 rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-600 dark:bg-zinc-900 dark:text-white"
                >
            </div>

            <form method="POST" action="{{ route('admin.registrations.export') }}">
                @csrf
                <button
                    type="submit"
                    class="inline-flex min-h-11 items-center justify-center rounded-lg border border-blue-700 px-4 py-2.5 text-sm font-semibold text-blue-700 hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-blue-700 dark:border-blue-400 dark:text-blue-300"
                >
                    Exportar CSV
                </button>
            </form>
        </div>
    </div>

    @if ($dataState === 'error')
        <p role="alert" data-registrations-error class="text-sm text-red-700 dark:text-red-300">
            {{ $loadError }}
        </p>
    @elseif ($dataState === 'empty')
        <p data-registrations-empty class="text-sm text-zinc-600 dark:text-zinc-300">
            Todavía no hay inscripciones registradas.
        </p>
    @else
        {{-- Desktop/tablet: table. Hidden below sm so mobile never has to
        scroll a table horizontally (see the card list right after). --}}
        <div class="hidden overflow-x-auto rounded-xl border border-zinc-200 sm:block dark:border-zinc-700">
            <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
                <thead class="bg-zinc-50 dark:bg-zinc-800">
                    <tr class="text-left text-xs font-medium tracking-wide text-zinc-600 uppercase dark:text-zinc-300">
                        <th scope="col" class="px-4 py-3">Nombre y apellidos</th>
                        <th scope="col" class="px-4 py-3">Correo</th>
                        <th scope="col" class="px-4 py-3">Teléfono</th>
                        <th scope="col" class="px-4 py-3">Fotos/vídeos</th>
                        <th scope="col" class="px-4 py-3">Newsletter</th>
                        <th scope="col" class="px-4 py-3">Fecha</th>
                        <th scope="col" class="px-4 py-3"><span class="sr-only">Acciones</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($registrations as $registration)
                        <tr wire:key="registration-{{ $registration->id }}" data-registration-row>
                            <td class="px-4 py-3 text-zinc-950 dark:text-white">{{ $registration->full_name }}</td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-300">{{ $registration->email }}</td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-300">{{ $registration->phone }}</td>
                            <td class="px-4 py-3">
                                <x-admin.consent-badge :value="$registration->photo_video_consent" />
                            </td>
                            <td class="px-4 py-3">
                                <x-admin.consent-badge :value="$registration->newsletter_opt_in" />
                            </td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-300">
                                <time datetime="{{ $registration->created_at?->toIso8601String() }}">
                                    {{ $registration->created_at?->setTimezone('Atlantic/Canary')->translatedFormat('d/m/Y · H:i') }}
                                </time>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <button
                                    type="button"
                                    data-registration-delete
                                    wire:click="deleteRegistration({{ $registration->id }})"
                                    wire:confirm="¿Eliminar la inscripción de {{ $registration->full_name }}? Esta acción no se puede deshacer."
                                    wire:loading.attr="disabled"
                                    class="inline-flex min-h-9 items-center justify-center rounded-lg border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-red-700 dark:border-red-800 dark:text-red-300 dark:hover:bg-red-950/30"
                                >
                                    Eliminar
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{-- Mobile: one card per registration instead of a cramped table. --}}
        <ul class="grid gap-3 sm:hidden">
            @foreach ($registrations as $registration)
                <li
                    wire:key="registration-card-{{ $registration->id }}"
                    data-registration-card
                    class="space-y-2 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900"
                >
                    <p class="font-semibold text-zinc-950 dark:text-white">{{ $registration->full_name }}</p>
                    <p class="text-sm text-zinc-600 dark:text-zinc-300">{{ $registration->email }}</p>
                    <p class="text-sm text-zinc-600 dark:text-zinc-300">{{ $registration->phone }}</p>
                    <p class="flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-300">
                        Fotos/vídeos: <x-admin.consent-badge :value="$registration->photo_video_consent" />
                    </p>
                    <p class="flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-300">
                        Newsletter: <x-admin.consent-badge :value="$registration->newsletter_opt_in" />
                    </p>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                        <time datetime="{{ $registration->created_at?->toIso8601String() }}">
                            {{ $registration->created_at?->setTimezone('Atlantic/Canary')->translatedFormat('d M · H:i') }}
                        </time>
                    </p>
                    <button
                        type="button"
                        data-registration-delete
                        wire:click="deleteRegistration({{ $registration->id }})"
                        wire:confirm="¿Eliminar la inscripción de {{ $registration->full_name }}? Esta acción no se puede deshacer."
                        wire:loading.attr="disabled"
                        class="mt-1 inline-flex min-h-9 items-center justify-center rounded-lg border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-red-700 dark:border-red-800 dark:text-red-300 dark:hover:bg-red-950/30"
                    >
                        Eliminar
                    </button>
                </li>
            @endforeach
        </ul>
    @endif
</div>
