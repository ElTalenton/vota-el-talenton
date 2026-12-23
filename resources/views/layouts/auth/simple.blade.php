<!DOCTYPE html>
<html lang="es" class="dark">
    <head>
        @include('partials.head', [
            'brandName' => 'El Talentón 2026',
            'titleSeparator' => ' | ',
        ])
    </head>
    <body class="min-h-screen bg-white antialiased dark:bg-linear-to-b dark:from-neutral-950 dark:to-neutral-900">
        <a
            href="#contenido-principal"
            class="sr-only focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-3 focus:font-semibold focus:text-zinc-950 focus:shadow-lg focus:outline-2 focus:outline-offset-2 focus:outline-orange-600"
        >
            Saltar al contenido principal
        </a>

        <div class="bg-background flex min-h-svh flex-col items-center justify-center gap-6 p-6 md:p-10">
            <div class="flex w-full max-w-sm flex-col gap-2">
                <a href="{{ route('home') }}" class="mb-4 flex min-h-11 items-center justify-center" aria-label="El Talentón 2026, inicio" wire:navigate>
                    <img src="/images/brand/logo-blanco.png" alt="El Talentón" width="500" height="103" class="h-9 w-auto">
                </a>

                <main id="contenido-principal" tabindex="-1">
                    <div class="flex flex-col gap-6">
                        {{ $slot }}
                    </div>
                </main>
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
