import '@fontsource/rubik/latin-400.css';
import '@fontsource/rubik/latin-500.css';
import '@fontsource/rubik/latin-600.css';
import '@fontsource/rubik/latin-700.css';
import '@fontsource/poppins/latin-600.css';

const initializePublicHeader = () => {
    const publicHeader = document.querySelector('[data-public-header]');

    if (!publicHeader) {
        return;
    }

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        publicHeader.removeAttribute('data-compact');
        return;
    }

    let ticking = false;

    const updateHeader = () => {
        publicHeader.toggleAttribute('data-compact', window.scrollY > 24);
        ticking = false;
    };

    const requestHeaderUpdate = () => {
        if (ticking) {
            return;
        }

        ticking = true;
        window.requestAnimationFrame(updateHeader);
    };

    updateHeader();

    window.addEventListener('scroll', requestHeaderUpdate, { passive: true });
};

const initializeHomeMotion = () => {
    const homePage = document.querySelector('[data-home-page]');

    if (
        !homePage ||
        window.matchMedia('(prefers-reduced-motion: reduce)').matches ||
        !('IntersectionObserver' in window)
    ) {
        return;
    }

    const revealTargets = Array.from(homePage.querySelectorAll('[data-home-reveal]'));

    if (revealTargets.length === 0) {
        return;
    }

    homePage.classList.add('home-motion-ready');

    const reveal = (target) => {
        target.classList.add('home-revealed');
        observer.unobserve(target);
    };

    const observer = new IntersectionObserver(
        (entries) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) {
                    return;
                }

                reveal(entry.target);
            });
        },
        { threshold: 0.12, rootMargin: '0px 0px -6% 0px' },
    );

    revealTargets.forEach((target) => observer.observe(target));

    // Safety net: landing directly on an in-page anchor (e.g. a deep link to
    // #inscripcion) can scroll the page before the observer's first
    // intersection check settles, in some browsers leaving that content
    // permanently invisible. Content must never stay hidden, so force it
    // visible shortly after load regardless of observer timing.
    window.setTimeout(() => {
        revealTargets.forEach((target) => {
            if (!target.classList.contains('home-revealed')) {
                reveal(target);
            }
        });
    }, 1200);
};

const initializeCountdown = () => {
    const countdown = document.querySelector('[data-countdown]');

    if (!countdown) {
        return;
    }

    const opensAt = Date.parse(countdown.dataset.countdownOpensAt ?? '');

    if (Number.isNaN(opensAt)) {
        return;
    }

    const daysEl = countdown.querySelector('[data-countdown-days]');
    const hoursEl = countdown.querySelector('[data-countdown-hours]');
    const minutesEl = countdown.querySelector('[data-countdown-minutes]');
    const secondsEl = countdown.querySelector('[data-countdown-seconds]');
    let reloaded = false;

    const pad = (value) => String(value).padStart(2, '0');
    let intervalId;

    const tick = () => {
        const remainingMs = opensAt - Date.now();

        if (remainingMs <= 0) {
            if (daysEl) daysEl.textContent = '0';
            if (hoursEl) hoursEl.textContent = '00';
            if (minutesEl) minutesEl.textContent = '00';
            if (secondsEl) secondsEl.textContent = '00';

            if (!reloaded) {
                reloaded = true;
                window.clearInterval(intervalId);
                // The countdown reaching zero never opens voting by itself; it
                // only prompts a fresh page load so the server can decide.
                window.location.reload();
            }

            return;
        }

        const remainingSeconds = Math.floor(remainingMs / 1000);
        const days = Math.floor(remainingSeconds / 86400);
        const hours = Math.floor((remainingSeconds % 86400) / 3600);
        const minutes = Math.floor((remainingSeconds % 3600) / 60);
        const seconds = remainingSeconds % 60;

        if (daysEl) daysEl.textContent = String(days);
        if (hoursEl) hoursEl.textContent = pad(hours);
        if (minutesEl) minutesEl.textContent = pad(minutes);
        if (secondsEl) secondsEl.textContent = pad(seconds);
    };

    tick();
    intervalId = window.setInterval(tick, 1000);
};

const COOKIE_CONSENT_KEY = 'talenton_cookie_consent_v1';
const COOKIE_CONSENT_VERSION = 1;
const COOKIE_CONSENT_MAX_AGE_MS = 365 * 24 * 60 * 60 * 1000;

const readCookieConsent = () => {
    try {
        const rawValue = window.localStorage.getItem(COOKIE_CONSENT_KEY);

        if (!rawValue) {
            return null;
        }

        const value = JSON.parse(rawValue);
        const savedAt = Date.parse(value?.savedAt ?? '');

        if (
            value?.version !== COOKIE_CONSENT_VERSION ||
            !Number.isFinite(savedAt) ||
            Date.now() - savedAt > COOKIE_CONSENT_MAX_AGE_MS
        ) {
            window.localStorage.removeItem(COOKIE_CONSENT_KEY);

            return null;
        }

        return value;
    } catch {
        return null;
    }
};

const writeCookieConsent = (choice, externalMedia) => {
    const consent = {
        choice,
        externalMedia,
        version: COOKIE_CONSENT_VERSION,
        savedAt: new Date().toISOString(),
    };

    try {
        window.localStorage.setItem(COOKIE_CONSENT_KEY, JSON.stringify(consent));
    } catch {
        // The public site remains usable when a browser disallows local storage.
    }

    document.dispatchEvent(new CustomEvent('talenton:cookie-consent-changed', { detail: consent }));
};

const initializeExternalMedia = () => {
    const mediaContainers = Array.from(document.querySelectorAll('[data-external-media]'));

    if (mediaContainers.length === 0) {
        return;
    }

    const renderPlaceholder = (container) => {
        if (container.querySelector('[data-external-media-placeholder]')) {
            return;
        }

        container.replaceChildren();

        const placeholder = document.createElement('div');
        placeholder.className = 'project-page__video-consent';
        placeholder.dataset.externalMediaPlaceholder = '';

        const text = document.createElement('p');
        text.textContent = 'Este vídeo se carga desde YouTube cuando aceptas el contenido externo.';

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'home-button home-button--outline-brand';
        button.dataset.cookieOpen = '';
        button.textContent = 'Configurar cookies';

        placeholder.append(text, button);
        container.append(placeholder);
    };

    const renderFrame = (container) => {
        if (container.querySelector('iframe')) {
            return;
        }

        const source = container.dataset.externalMediaSrc;

        if (!source) {
            return;
        }

        const frame = document.createElement('iframe');
        frame.src = source;
        frame.title = container.dataset.externalMediaTitle ?? 'Vídeo de presentación';
        frame.loading = 'lazy';
        frame.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
        frame.allowFullscreen = true;

        container.replaceChildren(frame);
    };

    const applyConsent = (consent) => {
        const externalMediaAllowed = consent?.externalMedia === true;

        mediaContainers.forEach((container) => {
            if (externalMediaAllowed) {
                renderFrame(container);
            } else {
                renderPlaceholder(container);
            }
        });
    };

    applyConsent(readCookieConsent());
    document.addEventListener('talenton:cookie-consent-changed', (event) => applyConsent(event.detail));
    window.addEventListener('storage', (event) => {
        if (event.key === COOKIE_CONSENT_KEY) {
            applyConsent(readCookieConsent());
        }
    });
};

const initializeCookieConsent = () => {
    const dialog = document.querySelector('[data-cookie-consent]');

    if (!dialog) {
        return;
    }

    const intro = dialog.querySelector('[data-cookie-consent-intro]');
    const preferences = dialog.querySelector('[data-cookie-consent-preferences]');
    const externalMediaInput = dialog.querySelector('[data-cookie-external-media]');
    let returnFocusTo = null;

    const focusableElements = () => Array.from(dialog.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
    )).filter((element) => !element.closest('[hidden]'));

    const setView = (view) => {
        const showPreferences = view === 'preferences';
        intro.hidden = showPreferences;
        preferences.hidden = !showPreferences;
    };

    const close = () => {
        dialog.hidden = true;
        document.body.classList.remove('cookie-consent-open');

        if (returnFocusTo instanceof HTMLElement && document.contains(returnFocusTo)) {
            returnFocusTo.focus();
        }

        returnFocusTo = null;
    };

    const open = (view = 'intro', opener = document.activeElement) => {
        returnFocusTo = opener instanceof HTMLElement ? opener : null;
        const consent = readCookieConsent();
        externalMediaInput.checked = consent?.externalMedia === true;
        setView(view);
        dialog.hidden = false;
        document.body.classList.add('cookie-consent-open');

        window.requestAnimationFrame(() => {
            const initialFocus = view === 'preferences'
                ? externalMediaInput
                : dialog.querySelector('[data-cookie-consent-action="accept"]');
            initialFocus?.focus();
        });
    };

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const opener = target?.closest('[data-cookie-open]');

        if (opener) {
            event.preventDefault();
            open('preferences', opener);

            return;
        }

        if (! dialog.hidden && target?.closest('[data-cookie-close]')) {
            close();

            return;
        }

        const action = target?.closest('[data-cookie-consent-action]')?.dataset.cookieConsentAction;

        if (! action) {
            return;
        }

        if (action === 'accept') {
            writeCookieConsent('accepted', true);
            close();
        } else if (action === 'deny') {
            writeCookieConsent('denied', false);
            close();
        } else if (action === 'preferences') {
            setView('preferences');
            window.requestAnimationFrame(() => externalMediaInput.focus());
        } else if (action === 'back') {
            setView('intro');
            window.requestAnimationFrame(() => dialog.querySelector('[data-cookie-consent-action="accept"]')?.focus());
        } else if (action === 'save') {
            writeCookieConsent('custom', externalMediaInput.checked);
            close();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (dialog.hidden) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            close();

            return;
        }

        if (event.key !== 'Tab') {
            return;
        }

        const focusable = focusableElements();

        if (focusable.length === 0) {
            event.preventDefault();

            return;
        }

        const first = focusable[0];
        const last = focusable.at(-1);

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (! event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    if (! readCookieConsent()) {
        open();
    }
};

const initializePublicPage = () => {
    initializePublicHeader();
    initializeHomeMotion();
    initializeCountdown();
    initializeExternalMedia();
    initializeCookieConsent();
};

initializePublicPage();
