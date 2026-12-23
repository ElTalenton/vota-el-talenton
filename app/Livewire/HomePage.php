<?php

namespace App\Livewire;

use App\Enums\VotingWindowStatus;
use App\Models\Project;
use App\Models\VotingWindow;
use App\Voting\Context\RouteVotingContext;
use App\Voting\Results\BuildBetaResultPreview;
use App\Voting\Results\PublicResultProjection;
use App\Voting\Results\ResolvePublicResultProjection;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Throwable;

class HomePage extends Component
{
    /**
     * @var array<string, array{
     *     glyph: string,
     *     chip: string,
     *     title: string,
     *     text: string,
     *     action: array{href: string, statusLabel: string, linksToProjectVote: bool}
     * }>
     */
    private const STATUSES = [
        'proximamente' => [
            'glyph' => '◔',
            'chip' => 'Próximamente',
            'title' => 'La votación se abrirá próximamente',
            'text' => 'El público tendrá la oportunidad de elegir su proyecto favorito. Tu voto contará para decidir el 30 % del resultado final.',
            'action' => [
                'href' => '#estado-votacion',
                'statusLabel' => 'Votación próximamente',
                'linksToProjectVote' => false,
            ],
        ],
        'abierta' => [
            'glyph' => '●',
            'chip' => 'Votación abierta',
            'title' => 'Ya puedes votar',
            'text' => 'Elige una candidatura y confirma con el código que llega a tu correo.',
            'action' => [
                'href' => '/votar',
                'statusLabel' => 'Votación disponible',
                'linksToProjectVote' => true,
            ],
        ],
        'cerrada' => [
            'glyph' => '■',
            'chip' => 'Votación cerrada',
            'title' => 'El plazo ha terminado',
            'text' => 'Gracias por participar. Los proyectos siguen consultables; el recuento no se publica en esta página.',
            'action' => [
                'href' => '#estado-votacion',
                'statusLabel' => 'Votación cerrada',
                'linksToProjectVote' => false,
            ],
        ],
        'error' => [
            'glyph' => '!',
            'chip' => 'Incidencia',
            'title' => 'No podemos registrar votos ahora',
            'text' => 'Estamos revisando el servicio de verificación. Vuelve a intentarlo en unos minutos.',
            'action' => [
                'href' => '#estado-votacion',
                'statusLabel' => 'Votación no disponible temporalmente',
                'linksToProjectVote' => false,
            ],
        ],
    ];

    public function render(
        VotingWindowService $windowService,
        ResolvePublicResultProjection $results,
        RouteVotingContext $contextResolver,
        BuildBetaResultPreview $preview,
    ): View {
        $context = $contextResolver->current();
        try {
            $window = VotingWindow::query()
                ->where('event_key', $context->eventKey)
                ->first();
            $windowStatus = $windowService->status($window);
        } catch (Throwable) {
            $window = null;
            $windowStatus = VotingWindowStatus::TemporaryError;
        }

        $statusKey = match ($windowStatus) {
            VotingWindowStatus::Upcoming => 'proximamente',
            VotingWindowStatus::Open => 'abierta',
            VotingWindowStatus::Closed => 'cerrada',
            VotingWindowStatus::TemporaryError => 'error',
        };
        $voteAction = self::STATUSES[$statusKey]['action'];
        if ($context->isBeta()) {
            $voteAction['href'] = $windowStatus === VotingWindowStatus::Open ? '/beta/votar' : '#estado-votacion';
        }
        $showVoteActions = $windowStatus !== VotingWindowStatus::Closed;
        $publicResult = match (true) {
            $context->isBeta() && request()->boolean('preview_results') => $preview->execute(),
            $windowStatus === VotingWindowStatus::Closed => $results->execute($window instanceof VotingWindow ? $window : null),
            default => new PublicResultProjection(null, null),
        };
        $status = self::STATUSES[$statusKey];

        if ($statusKey === 'cerrada' && ($publicResult->hasPopularWinner() || $publicResult->hasFinalWinner())) {
            $status['text'] = 'Gracias por participar. El equipo de El Talentón ha revisado y confirmado los resultados publicados.';
        }

        return view('livewire.home-page', [
            'projects' => Project::query()->published()->orderedForDisplay()->get(),
            'statusKey' => $statusKey,
            'status' => $status,
            'voteAction' => $voteAction,
            'showVoteActions' => $showVoteActions,
            'publicResult' => $publicResult,
            'isBeta' => $context->isBeta(),
            'countdown' => $statusKey === 'proximamente'
                ? $this->countdown($window instanceof VotingWindow ? $window->opens_at : null)
                : null,
        ])->layout('components.layouts.public', [
            'title' => 'Voto popular | El Talentón 2026',
            'footerConnected' => true,
            'showInstitutionalFooter' => true,
            'voteAction' => $voteAction,
            'beta' => $context->isBeta(),
        ]);
    }

    /**
     * @return array{opensAtUtc: string, days: int, hours: int, minutes: int, seconds: int}|null
     */
    private function countdown(?CarbonInterface $opensAt): ?array
    {
        if ($opensAt === null) {
            return null;
        }

        $remainingSeconds = max(0, $opensAt->getTimestamp() - CarbonImmutable::now('UTC')->getTimestamp());

        return [
            'opensAtUtc' => $opensAt->toIso8601String(),
            'days' => intdiv($remainingSeconds, 86400),
            'hours' => intdiv($remainingSeconds % 86400, 3600),
            'minutes' => intdiv($remainingSeconds % 3600, 60),
            'seconds' => $remainingSeconds % 60,
        ];
    }
}
