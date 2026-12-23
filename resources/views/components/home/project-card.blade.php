@props([
    'project',
    'voteAction',
    'showVoteAction' => true,
    'beta' => false,
])

@php
    $tone = (($project->display_order - 1) % 3) + 1;
    $detailUrl = ($beta ? '/beta' : '').\App\Support\PublicProjectUrl::detail($project->slug);
    $voteUrl = $voteAction['linksToProjectVote']
        ? ($beta ? '/beta' : '').\App\Support\PublicProjectUrl::vote($project->slug)
        : $voteAction['href'];
    $imageUrl = \App\Support\PublicMediaUrl::resolve($project->image_path);
    // OCTAVA MODULAR's official cover is a wide presentation slide (title +
    // subtitle + illustration) rather than a photo, and Alisios's is a tall
    // vertical poster dense with text (title, route stops, bus). Cropping
    // either with the usual object-fit: cover would cut off text. Render
    // them uncropped instead, like the material gallery already does on the
    // detail page.
    $imageFitContain = in_array($project->slug, ['la-palma-octava-modular', 'la-gomera-alisios'], true);
@endphp

<article class="project-card project-card--tone-{{ $tone }}" data-home-reveal>
    <div class="project-card__media {{ $imageUrl ? 'project-card__media--photo' : 'project-card__media--fallback' }}">
        @if ($imageUrl)
            <img class="project-card__image {{ $imageFitContain ? 'project-card__image--contain' : '' }}" src="{{ $imageUrl }}" alt="Imagen de presentación del proyecto {{ $project->project_name }}" loading="lazy" decoding="async">
        @else
            <span class="project-card__blob project-card__blob--large" aria-hidden="true"></span>
            <span class="project-card__blob project-card__blob--small" aria-hidden="true"></span>
            <x-project-name-fallback :project="$project" />
        @endif
        <span class="project-card__number">
            <span class="sr-only">Candidatura número </span>{{ str_pad((string) $project->display_order, 2, '0', STR_PAD_LEFT) }}
        </span>
        <span class="project-card__island">{{ $project->island }}</span>
    </div>

    <div class="project-card__body">
        <p class="project-card__team">{{ $project->team_name }}</p>
        <h3>{{ $project->project_name }}</h3>
        <p class="project-card__summary">{{ $project->summary }}</p>

        <div class="project-card__actions">
            <a class="project-card__primary" href="{{ $detailUrl }}" aria-label="Conocer el proyecto: {{ $project->project_name }}">
                Conocer el proyecto
                <span class="project-card__arrow" aria-hidden="true">→</span>
            </a>
            @if ($showVoteAction)
                <a class="project-card__secondary" href="{{ $voteUrl }}" aria-label="Votar este: {{ $project->project_name }} — {{ $voteAction['statusLabel'] }}">Votar este</a>
            @endif
        </div>
    </div>
</article>
