<form
    wire:submit="save"
    x-data
    x-on:voting-window-validation-failed.window="$nextTick(() => ['opens-at-local', 'closes-at-local'].includes($event.detail.target) && document.getElementById($event.detail.target)?.focus())"
    class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900"
>
    <p class="text-sm leading-6 text-zinc-600 dark:text-zinc-300">
        Interpreta las fechas en hora de Canarias. El servidor las guarda como instantes UTC y decide el estado de la votación.
    </p>

    <div class="grid gap-5 sm:grid-cols-2">
        <div>
            <label for="opens-at-local" class="block text-sm font-semibold text-zinc-950 dark:text-white">
                Apertura · Hora de Canarias
            </label>
            <input
                id="opens-at-local"
                type="datetime-local"
                wire:model="opensAtLocal"
                aria-invalid="{{ $errors->has('opensAtLocal') ? 'true' : 'false' }}"
                aria-describedby="opens-at-help @error('opensAtLocal') opens-at-error @enderror"
                class="mt-2 min-h-11 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-950 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
            >
            <p id="opens-at-help" class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">Déjala vacía para mantener el estado «Próximamente».</p>
            @error('opensAtLocal')
                <p id="opens-at-error" role="alert" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="closes-at-local" class="block text-sm font-semibold text-zinc-950 dark:text-white">
                Cierre · Hora de Canarias
            </label>
            <input
                id="closes-at-local"
                type="datetime-local"
                wire:model="closesAtLocal"
                aria-invalid="{{ $errors->has('closesAtLocal') ? 'true' : 'false' }}"
                aria-describedby="closes-at-help @error('closesAtLocal') closes-at-error @enderror"
                class="mt-2 min-h-11 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-950 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
            >
            <p id="closes-at-help" class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">Puede quedar vacía si no hay un cierre automático configurado.</p>
            @error('closesAtLocal')
                <p id="closes-at-error" role="alert" class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
        <button
            type="submit"
            wire:loading.attr="disabled"
            wire:target="save"
            class="inline-flex min-h-11 items-center justify-center rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 disabled:cursor-wait disabled:opacity-70"
        >
            <span wire:loading.remove wire:target="save">Guardar ventana</span>
            <span wire:loading wire:target="save">Guardando…</span>
        </button>

        <p role="status" aria-live="polite" class="min-h-6 text-sm font-medium">
            @if ($statusMessage !== null)
                <span class="text-green-700 dark:text-green-300">{{ $statusMessage }}</span>
            @elseif ($saveError !== null)
                <span class="text-red-700 dark:text-red-300">{{ $saveError }}</span>
            @endif
        </p>
    </div>
</form>
