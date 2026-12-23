@props(['value'])

<span
    data-consent-badge="{{ $value ? 'si' : 'no' }}"
    @class([
        'inline-flex min-w-11 items-center justify-center rounded-full px-2.5 py-1 text-xs font-semibold',
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' => $value,
        'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' => ! $value,
    ])
>{{ $value ? 'Sí' : 'No' }}</span>
