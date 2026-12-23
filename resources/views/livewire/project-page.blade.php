<div class="project-page" data-project-page>
    <nav class="project-page__return project-page__return--start" aria-label="Navegación de candidatura" data-project-part="return-start">
        <a href="{{ $projectsUrl }}">← Volver a las candidaturas</a>
    </nav>

    <div class="project-page__metadata" data-project-part="metadata">
        <p class="project-page__island">{{ $project->island }}</p>
        <p class="project-page__team">{{ $project->team_name }}</p>
    </div>

    <div class="project-page__heading" data-project-part="heading">
        <h1>{{ $project->project_name }}</h1>
    </div>

    <div class="project-page__description" data-project-part="description">
        <p class="project-page__lead">{{ $project->summary }}</p>
        @foreach (explode("\n\n", $project->description) as $paragraph)
            @continue(trim($paragraph) === '')
            <p>{{ $paragraph }}</p>
        @endforeach
    </div>

    @if ($externalUrl)
        <p class="project-page__external" data-project-part="external-link">
            <a class="home-button home-button--outline-brand" href="{{ $externalUrl }}" target="_blank" rel="noopener noreferrer">
                {{ $project->external_url_label ?? 'Ver más' }}
                <span class="sr-only"> (se abre en una pestaña nueva)</span>
            </a>
        </p>
    @endif

    @if ($videoEmbedUrl)
        <section class="project-page__section project-page__video" aria-labelledby="project-video-heading" data-project-part="video">
            <h2 id="project-video-heading">Vídeo de presentación</h2>
            <div
                class="project-page__video-frame"
                @if (! $isBeta)
                    data-external-media
                    data-external-media-src="{{ $videoEmbedUrl }}"
                    data-external-media-title="Vídeo de presentación de {{ $project->project_name }}"
                @endif
            >
                @if ($isBeta)
                    <iframe
                        src="{{ $videoEmbedUrl }}"
                        title="Vídeo de presentación de {{ $project->project_name }}"
                        loading="lazy"
                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                        allowfullscreen
                    ></iframe>
                @else
                    <div class="project-page__video-consent">
                        <p>Este vídeo se carga desde YouTube cuando aceptas el contenido externo.</p>
                        <button class="home-button home-button--outline-brand" type="button" data-cookie-open>Configurar cookies</button>
                    </div>
                @endif
            </div>
        </section>
    @endif

    <section class="project-page__section project-page__cover" aria-labelledby="project-cover-heading" data-project-part="cover">
        <h2 id="project-cover-heading">El equipo</h2>

        @if ($logoUrl || $imageUrl)
            <div class="project-page__material-list">
                @if ($logoUrl)
                    <figure class="project-page__material-item project-page__material-item--logo">
                        <img src="{{ $logoUrl }}" alt="Logotipo de {{ $project->project_name }}" loading="lazy" decoding="async">
                    </figure>
                @endif

                @if ($imageUrl)
                    <figure class="project-page__material-item">
                        <img src="{{ $imageUrl }}" alt="Imagen de presentación del proyecto {{ $project->project_name }}" loading="lazy" decoding="async">
                    </figure>
                @endif
            </div>
        @else
            <div class="project-page__material-fallback">
                <x-project-name-fallback :project="$project" />
            </div>
        @endif
    </section>

    <section class="project-page__section project-page__members" aria-labelledby="project-members-heading" data-project-part="members">
        <h2 id="project-members-heading">Integrantes</h2>
        <ol>
            @foreach ($project->members as $member)
                <li>{{ $member->name }}</li>
            @endforeach
        </ol>
    </section>

    @if ($showVoteAction)
        <div class="project-page__vote" data-project-part="vote">
            <a class="button button--warm" href="{{ $voteUrl }}">Votar por este proyecto</a>
        </div>
    @endif

    <nav class="project-page__return project-page__return--end" aria-label="Navegación de candidatura" data-project-part="return-end">
        <a href="{{ $projectsUrl }}">Volver a las candidaturas</a>
    </nav>
</div>
