<section
    id="inscripcion"
    class="home-registration"
    aria-labelledby="inscripcion-titulo"
    x-data
    x-on:registration-field-error.window="$nextTick(() => ['registration-full-name', 'registration-email', 'registration-phone', 'registration-consent', 'registration-newsletter', 'registration-status'].includes($event.detail.target) && document.getElementById($event.detail.target)?.focus())"
>
    <svg class="home-registration__curve" data-chapter-curve viewBox="0 0 1440 130" preserveAspectRatio="none" aria-hidden="true">
        <path d="M0,60 C240,10 470,110 742,64 C990,22 1216,90 1440,50 L1440,0 L0,0 Z" fill="#FFFFFF" />
    </svg>
    <div class="home-section-inner home-registration__inner">
        <div class="home-registration__intro">
            <p class="home-eyebrow home-eyebrow--dateline">Final de El Talentón · 12 de septiembre de 2026 · Teatro Circo de Marte, Santa Cruz de La Palma</p>
            <h2 id="inscripcion-titulo">¡Reserva tu plaza para la Final Regional de El Talentón!</h2>
            <p>La gran final está a punto de llegar y queremos contar contigo.</p>
            <p>La entrada es gratuita, pero es necesario reservar tu plaza previamente para poder asistir al evento.</p>
            <p>👉 Completa el formulario y asegura tu sitio. ¡Nos vemos en la final!</p>
        </div>

        @if ($registered)
            <div class="home-registration__confirmation" role="status" tabindex="-1" data-programmatic-focus data-registration-focus>
                <h3><span class="home-registration__confirmation-check" aria-hidden="true">&#10003;</span> Tu plaza ha quedado registrada</h3>
                <p>Te esperamos en la <strong>Final de El Talentón</strong>, el <strong>12 de septiembre de 2026</strong> en el <strong>Teatro Circo de Marte</strong> (Santa Cruz de La Palma).</p>
                <p>También recibirás por correo la confirmación con el lugar, los horarios y el programa completo.</p>
                <div class="home-registration__confirmation-actions">
                    <a class="home-button home-button--outline-brand" href="#proyectos">Ver los proyectos</a>
                </div>
            </div>
        @else
            <form class="home-registration__form" wire:submit="submit" novalidate>
                <p id="registration-status" tabindex="-1" role="status" aria-live="polite" class="home-registration__status">
                    {{ $statusMessage }}
                </p>

                <div class="home-registration__grid">
                    <div class="home-registration__field">
                        <label for="registration-full-name">Nombre y apellidos *</label>
                        <input
                            id="registration-full-name"
                            type="text"
                            autocomplete="name"
                            wire:model="fullName"
                            aria-invalid="{{ $errors->has('fullName') ? 'true' : 'false' }}"
                            aria-describedby="@error('fullName') registration-full-name-error @enderror"
                        >
                        @error('fullName')
                            <p id="registration-full-name-error" class="home-registration__error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="home-registration__field">
                        <label for="registration-email">Correo electrónico *</label>
                        <input
                            id="registration-email"
                            type="email"
                            inputmode="email"
                            autocomplete="email"
                            wire:model="email"
                            aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                            aria-describedby="@error('email') registration-email-error @enderror"
                        >
                        @error('email')
                            <p id="registration-email-error" class="home-registration__error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="home-registration__field">
                        <label for="registration-phone">Teléfono *</label>
                        <input
                            id="registration-phone"
                            type="tel"
                            inputmode="tel"
                            autocomplete="tel"
                            wire:model="phone"
                            aria-invalid="{{ $errors->has('phone') ? 'true' : 'false' }}"
                            aria-describedby="@error('phone') registration-phone-error @enderror"
                        >
                        @error('phone')
                            <p id="registration-phone-error" class="home-registration__error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <fieldset
                    id="registration-consent"
                    class="home-registration__fieldset"
                    tabindex="-1"
                    aria-invalid="{{ $errors->has('photoVideoConsent') ? 'true' : 'false' }}"
                    aria-describedby="@error('photoVideoConsent') registration-consent-error @enderror"
                >
                    <legend>
                        <span class="home-registration__consent-heading">Uso de imágenes del evento</span>
                        <span class="home-registration__consent-question">¿Autorizas el uso de fotos o vídeos tomados durante el evento para difusión?</span>
                    </legend>
                    <div class="home-registration__radio-group">
                        <label>
                            <input type="radio" name="photo-video-consent" value="si" wire:model="photoVideoConsent">
                            Sí
                        </label>
                        <label>
                            <input type="radio" name="photo-video-consent" value="no" wire:model="photoVideoConsent">
                            No
                        </label>
                    </div>
                    @error('photoVideoConsent')
                        <p id="registration-consent-error" class="home-registration__error" role="alert">{{ $message }}</p>
                    @enderror
                </fieldset>

                <fieldset
                    id="registration-newsletter"
                    class="home-registration__fieldset"
                    tabindex="-1"
                    aria-invalid="{{ $errors->has('newsletterOptIn') ? 'true' : 'false' }}"
                    aria-describedby="@error('newsletterOptIn') registration-newsletter-error @enderror"
                >
                    <legend>
                        <span class="home-registration__consent-heading">Newsletter</span>
                        <span class="home-registration__consent-question">¿Te gustaría recibir noticias, novedades y próximos eventos a través de nuestra newsletter?</span>
                    </legend>
                    <div class="home-registration__radio-group">
                        <label>
                            <input type="radio" name="newsletter-opt-in" value="si" wire:model="newsletterOptIn">
                            Sí
                        </label>
                        <label>
                            <input type="radio" name="newsletter-opt-in" value="no" wire:model="newsletterOptIn">
                            No
                        </label>
                    </div>
                    @error('newsletterOptIn')
                        <p id="registration-newsletter-error" class="home-registration__error" role="alert">{{ $message }}</p>
                    @enderror
                </fieldset>

                {{-- Honeypot: deliberately not labelled "website"/"url"/"company", the
                names most autofill tools and browser extensions target regardless of
                visual hiding — a real user with such a tool filled this field and was
                wrongly rejected as a bot. --}}
                <div class="home-registration__honeypot" aria-hidden="true">
                    <label for="registration-extra-field">Referencia interna</label>
                    <input id="registration-extra-field" type="text" tabindex="-1" autocomplete="off" wire:model="website">
                </div>

                <p class="home-registration__privacy">
                    Usamos estos datos únicamente para gestionar tu asistencia a la final. La autorización de imágenes y la newsletter son elecciones independientes y no afectan a tu inscripción.
                    <a href="{{ route('legal.privacy') }}">Consulta la Política de privacidad.</a>
                </p>

                <div class="home-registration__actions">
                    <button
                        class="home-button home-button--warm"
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="submit"
                    >
                        <span wire:loading.remove wire:target="submit">Reservar mi plaza</span>
                        <span wire:loading wire:target="submit" class="home-registration__loading-label">
                            <span class="home-registration__loading-spinner" aria-hidden="true"></span>Reservando…
                        </span>
                    </button>
                </div>
            </form>
        @endif
    </div>
</section>
