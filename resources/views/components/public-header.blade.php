@props(['beta' => false])

@php
    $prefix = $beta ? '/beta' : '';
    $projectsHref = request()->routeIs('*.home', 'home') ? '#proyectos' : $prefix.'/#proyectos';
    $stepsHref = request()->routeIs('*.home', 'home') ? '#pasos' : $prefix.'/#pasos';
    $registrationHref = request()->routeIs('*.home', 'home') ? '#inscripcion' : $prefix.'/#inscripcion';
@endphp

<header class="public-header" data-public-header x-data="{ mobileNavOpen: false }" x-on:keydown.escape.window="mobileNavOpen = false">
    <div class="public-header__inner">
        <a class="public-header__brand" href="{{ $prefix ?: '/' }}" aria-label="El Talentón 2026, inicio">
            <img src="/images/brand/logo-azul.png" alt="El Talentón" width="500" height="103">
        </a>

        <nav
            id="public-header-nav"
            class="public-header__nav"
            aria-label="Navegación principal"
            :class="mobileNavOpen && 'public-header__nav--open'"
        >
            <a class="public-header__link" href="{{ $projectsHref }}" x-on:click="mobileNavOpen = false">Los proyectos</a>
            <a class="public-header__link" href="{{ $stepsHref }}" x-on:click="mobileNavOpen = false">Cómo se vota</a>
        </nav>

        <div class="public-header__actions">
            @if (! $beta && ! config('app.vota_archive_closed'))
                <a class="button button--warm public-header__cta" href="{{ $registrationHref }}">Reservar plaza</a>
            @endif

            <button
                type="button"
                class="public-header__toggle"
                aria-controls="public-header-nav"
                :aria-expanded="mobileNavOpen ? 'true' : 'false'"
                aria-label="Abrir menú de navegación"
                x-on:click="mobileNavOpen = !mobileNavOpen"
            >
                <span class="public-header__toggle-bar" aria-hidden="true"></span>
                <span class="public-header__toggle-bar" aria-hidden="true"></span>
                <span class="public-header__toggle-bar" aria-hidden="true"></span>
            </button>
        </div>
    </div>
</header>
