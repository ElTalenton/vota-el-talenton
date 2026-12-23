@props([
    'projects',
    'voteAction',
    'showVoteActions' => true,
    'beta' => false,
])

<section id="proyectos" class="home-projects-a2" aria-labelledby="proyectos-titulo">
    <div class="home-section-inner">
        <div class="home-projects-a2__heading" data-home-reveal>
            <p class="home-eyebrow home-eyebrow--warm">Nueve finalistas</p>
            <h2 id="proyectos-titulo">Las nueve candidaturas</h2>
        </div>

        <div class="home-projects-a2__grid">
            @foreach ($projects as $project)
                <x-home.project-card :project="$project" :vote-action="$voteAction" :show-vote-action="$showVoteActions" :beta="$beta" />
            @endforeach
        </div>
    </div>
</section>
