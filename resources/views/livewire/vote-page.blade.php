<section
    class="vote-page"
    aria-labelledby="vote-title"
    x-data
    x-on:vote-screen-changed.window="$nextTick(() => $root.querySelector('[data-vote-focus]')?.focus())"
    x-on:vote-field-error.window="$nextTick(() => ['vote-projects', 'vote-email', 'vote-code', 'vote-request-status'].includes($event.detail.target) && document.getElementById($event.detail.target)?.focus())"
>
    <div class="vote-page__shell">
        <header class="vote-page__heading">
            <h1 id="vote-title">Vota por una candidatura</h1>
            <p>Elige un proyecto, verifica tu correo y confirma tu voto.</p>
        </header>

        <div class="vote-page__notice" role="note">
            <strong>Un voto por correo verificado con controles adicionales.</strong>
            Tu correo solo se usa para verificar esta participación; no se utilizará para marketing.
        </div>

        @if ($selectedProject)
            <section class="vote-page__summary" aria-labelledby="vote-summary-title" data-vote-summary>
                <div>
                    <h2 id="vote-summary-title">Tu candidatura seleccionada</h2>
                    <dl>
                        <div>
                            <dt>Proyecto</dt>
                            <dd data-summary="project">{{ $selectedProject->project_name }}</dd>
                        </div>
                        <div>
                            <dt>Equipo</dt>
                            <dd data-summary="team">{{ $selectedProject->team_name }}</dd>
                        </div>
                        <div>
                            <dt>Isla</dt>
                            <dd data-summary="island">{{ $selectedProject->island }}</dd>
                        </div>
                    </dl>
                </div>

                @if (! in_array($screen, ['success', 'already-voted', 'window-unavailable'], true))
                    <button class="vote-page__text-button" type="button" wire:click="changeProject">
                        Cambiar candidatura
                    </button>
                @endif
            </section>
        @endif

        <div class="vote-page__panel" wire:key="vote-screen-{{ $screen }}">
            @if (($windowStatus !== \App\Enums\VotingWindowStatus::Open && ! in_array($screen, ['success', 'already-voted'], true)) || $screen === 'window-unavailable')
                <h2 id="vote-screen-title" tabindex="-1" data-programmatic-focus data-vote-focus>
                    @if ($windowStatus === \App\Enums\VotingWindowStatus::Upcoming)
                        Votación próximamente
                    @elseif ($windowStatus === \App\Enums\VotingWindowStatus::Closed)
                        Votación cerrada
                    @else
                        Error temporal
                    @endif
                </h2>
                <p>{{ $windowMessage }}</p>
                <div class="vote-page__actions">
                    <a class="button button--warm vote-page__primary" href="{{ $projectsUrl }}">Ver las candidaturas</a>
                </div>
            @elseif ($screen === 'selection')
                <h2 id="vote-screen-title" tabindex="-1" data-programmatic-focus data-vote-focus>Elige una candidatura</h2>

                @if ($selectionMessage)
                    <p class="vote-page__status" role="status" aria-live="polite">{{ $selectionMessage }}</p>
                @endif

                <form wire:submit="continueWithProject" novalidate>
                    <fieldset
                        id="vote-projects"
                        class="vote-page__fieldset"
                        data-vote-projects
                        tabindex="-1"
                        aria-invalid="{{ $errors->has('selectedProjectSlug') ? 'true' : 'false' }}"
                        aria-describedby="vote-projects-hint @error('selectedProjectSlug') vote-project-error @enderror"
                    >
                        <legend>Elige una candidatura</legend>
                        <p id="vote-projects-hint" class="vote-page__hint">Puedes elegir una sola candidatura y cambiarla antes de confirmar el voto.</p>

                        <div class="vote-page__project-list">
                            @foreach ($projects as $project)
                                <div class="vote-page__project-option" wire:key="vote-project-{{ $project->slug }}">
                                    <input
                                        id="vote-project-{{ $loop->iteration }}"
                                        type="radio"
                                        name="selected-project"
                                        value="{{ $project->slug }}"
                                        wire:model="selectedProjectSlug"
                                    >
                                    <label for="vote-project-{{ $loop->iteration }}">
                                        <strong>{{ $project->project_name }}</strong>
                                        <span>{{ $project->team_name }}</span>
                                        <span>{{ $project->island }}</span>
                                    </label>
                                </div>
                            @endforeach
                        </div>

                        @error('selectedProjectSlug')
                            <p id="vote-project-error" class="vote-page__error" role="alert">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <div class="vote-page__actions">
                        <button class="button button--warm vote-page__primary" type="submit">Continuar</button>
                    </div>
                </form>
            @elseif ($screen === 'email')
                <h2 id="vote-screen-title" tabindex="-1" data-programmatic-focus data-vote-focus>Introduce tu correo</h2>
                <p>Te enviaremos un código de seis cifras para verificarlo.</p>
                <p class="vote-page__hint">Si no encuentras el correo en tu bandeja de entrada, revisa Spam o Correo no deseado.</p>
                <p class="vote-page__hint">No crearemos una cuenta ni utilizaremos tu correo para marketing.</p>

                <form wire:submit="submitEmail" novalidate>
                    <div class="vote-page__field">
                        <label for="vote-email">Correo electrónico</label>
                        <input
                            id="vote-email"
                            type="email"
                            inputmode="email"
                            autocomplete="email"
                            wire:model="email"
                            aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                            aria-describedby="vote-email-hint @error('email') vote-email-error @enderror"
                        >
                        <p id="vote-email-hint" class="vote-page__hint">Se conservará cifrado solo mientras sea necesario para completar la verificación.</p>
                        @error('email')
                            <p id="vote-email-error" class="vote-page__error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="vote-page__actions">
                        <button class="button button--warm vote-page__primary" type="submit" wire:loading.attr="disabled" wire:target="submitEmail">
                            Enviar código
                        </button>
                        <button class="vote-page__text-button" type="button" wire:click="changeProject">Cambiar candidatura</button>
                    </div>
                </form>
            @elseif ($screen === 'code')
                <div wire:poll.5s="refreshResendAvailability" aria-hidden="true"></div>
                <h2 id="vote-screen-title" tabindex="-1" data-programmatic-focus data-vote-focus>Código enviado</h2>
                @if (filled($maskedEmail))
                    <p>Lo hemos enviado a <strong>{{ $maskedEmail }}</strong>.</p>
                @else
                    <p>Lo hemos enviado al correo que indicaste.</p>
                @endif
                <p class="vote-page__hint">¿No ves el correo? Revisa Spam o Correo no deseado.</p>
                <p class="vote-page__hint">El código caduca en diez minutos. Verificarlo todavía no registra tu voto.</p>

                <form wire:submit="submitCode" novalidate>
                    <div class="vote-page__field">
                        <label for="vote-code">Código de seis cifras</label>
                        <input
                            id="vote-code"
                            type="text"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            pattern="[0-9]{6}"
                            maxlength="6"
                            wire:model="code"
                            aria-invalid="{{ $errors->has('code') ? 'true' : 'false' }}"
                            aria-describedby="vote-code-hint @error('code') vote-code-error @enderror"
                        >
                        <p id="vote-code-hint" class="vote-page__hint">Escribe las seis cifras recibidas por correo.</p>
                        @error('code')
                            <p id="vote-code-error" class="vote-page__error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="vote-page__actions">
                        <button class="button button--warm vote-page__primary" type="submit" wire:loading.attr="disabled" wire:target="submitCode">
                            Verificar código
                        </button>
                        <button class="vote-page__text-button" type="button" wire:click="editEmail">Editar correo</button>
                        <button class="vote-page__text-button" type="button" wire:click="resendCode" wire:loading.attr="disabled" wire:target="resendCode">
                            Enviar otro código
                        </button>
                    </div>
                </form>
            @elseif ($screen === 'review')
                <h2 id="vote-screen-title" tabindex="-1" data-programmatic-focus data-vote-focus>Revisa tu voto</h2>
                <p>Tu correo está verificado. Confirma la candidatura que aparece arriba.</p>
                <p class="vote-page__hint">Puedes cambiar la candidatura antes de confirmar. Después de registrar el voto no podrás modificarlo.</p>

                <div class="vote-page__confirm" role="group" aria-labelledby="vote-confirm-project">
                    <span id="vote-confirm-project">Candidatura elegida</span>
                    <strong>{{ $selectedProject?->project_name }}</strong>
                    <span>{{ $selectedProject?->team_name }} · {{ $selectedProject?->island }}</span>
                </div>

                <div class="vote-page__actions">
                    <button class="button button--warm vote-page__primary" type="button" wire:click="confirmVote" wire:loading.attr="disabled" wire:target="confirmVote">
                        Confirmar voto
                    </button>
                    <button class="vote-page__text-button" type="button" wire:click="changeProject">Cambiar candidatura</button>
                    <button class="vote-page__text-button" type="button" wire:click="editEmail">Usar otro correo</button>
                </div>
            @elseif ($screen === 'success')
                <h2 id="vote-screen-title" tabindex="-1" data-programmatic-focus data-vote-focus>Tu voto se ha registrado</h2>
                <p>Gracias por participar en EL TALENTÓN 2026.</p>
                <p class="vote-page__success-note">El voto ya no se puede cambiar. No mostramos resultados en esta página.</p>
                <div class="vote-page__actions">
                    <a class="button button--warm vote-page__primary" href="/#proyectos">Ver las candidaturas</a>
                </div>
            @elseif ($screen === 'already-voted')
                <h2 id="vote-screen-title" tabindex="-1" data-programmatic-focus data-vote-focus>Este correo ya ha votado</h2>
                <p>Solo se admite un voto válido por correo verificado en esta convocatoria.</p>
                <div class="vote-page__actions">
                    <a class="button button--warm vote-page__primary" href="/#proyectos">Ver las candidaturas</a>
                </div>
            @endif
        </div>

        <div class="vote-page__status" role="status" aria-live="polite" aria-atomic="true">
            @if ($statusMessage)
                <p id="vote-request-status" tabindex="-1">{{ $statusMessage }}</p>
            @endif
        </div>
    </div>
</section>
