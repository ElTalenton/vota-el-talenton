<div data-home-page>
    <x-home.hero-a2 :beta="$isBeta" />

    <section class="home-status-a2" aria-labelledby="estado-votacion-titulo">
        <div class="home-section-inner home-status-a2__layout" data-home-reveal>
            <x-home.voting-status-panel :status-key="$statusKey" :status="$status" :countdown="$countdown" />
        </div>

        <svg class="home-status-a2__curve" data-chapter-curve viewBox="0 0 1440 130" preserveAspectRatio="none" aria-hidden="true">
            <path d="M0,96 C300,34 640,120 940,86 C1160,61 1310,26 1440,58 L1440,130 L0,130 Z" fill="#FFFFFF" />
        </svg>
    </section>

    <x-home.result-announcement :result="$publicResult" :beta="$isBeta" />

    <x-home.voting-steps :voting-active="$statusKey === 'abierta'" />
    <x-home.project-grid :projects="$projects" :vote-action="$voteAction" :show-vote-actions="$showVoteActions" :beta="$isBeta" />
    @if (! $isBeta)
        <x-home.programme />
        @if (config('app.vota_archive_closed'))
            <section id="inscripcion" class="home-registration" aria-labelledby="inscripcion-titulo">
                <svg class="home-registration__curve" data-chapter-curve viewBox="0 0 1440 130" preserveAspectRatio="none" aria-hidden="true">
                    <path d="M0,60 C240,10 470,110 742,64 C990,22 1216,90 1440,50 L1440,0 L0,0 Z" fill="#FFFFFF" />
                </svg>
                <div class="home-section-inner home-registration__inner">
                    <div class="home-registration__intro">
                        <p class="home-eyebrow home-eyebrow--dateline">Final de El Talentón · 12 de septiembre de 2026 · Teatro Circo de Marte, Santa Cruz de La Palma</p>
                        <h2 id="inscripcion-titulo">Inscripción cerrada</h2>
                    </div>
                </div>
            </section>
        @elseif (! (app()->isLocal() && config('app.demo_fixture')))
            <livewire:event-registration-form />
        @endif
    @endif
    <x-home.final-vote-cta :vote-action="$voteAction" :show-vote-action="$showVoteActions" />
</div>
