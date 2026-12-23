<?php

namespace App\Livewire\Admin;

use App\Enums\PopularVoteResultStatus;
use App\Enums\VotingWindowStatus;
use App\Models\FinalEventResult;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Admin\ArchivedResultsUnavailable;
use App\Voting\Admin\VotingMetricsRepository;
use App\Voting\Admin\VotingMetricsSnapshot;
use App\Voting\Context\VotingContext;
use App\Voting\Results\CalculatePopularVoteResult;
use App\Voting\Results\FinalEventResultPublicationException;
use App\Voting\Results\PopularVoteResultCalculationException;
use App\Voting\Results\PopularVoteResultPublicationException;
use App\Voting\Results\PublishFinalEventResult;
use App\Voting\Results\PublishPopularVoteResult;
use App\Voting\Results\UnpublishFinalEventResult;
use App\Voting\Results\UnpublishPopularVoteResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app', ['title' => 'Administración | El Talentón 2026'])]
class Dashboard extends Component
{
    #[Locked]
    public bool $isBeta = false;

    /**
     * @var list<array{
     *     display_order: int,
     *     project_name: string,
     *     team_name: string,
     *     island: string,
     *     valid_votes: int,
     *     percentage_tenths: int,
     *     is_published: bool
     * }>
     */
    #[Locked]
    public array $projectRows = [];

    #[Locked]
    public ?int $validVotes = null;

    public string $windowStatus = VotingWindowStatus::TemporaryError->value;

    public string $dataState = 'unavailable';

    public string $freshness = 'unavailable';

    public ?string $opensAtUtc = null;

    public ?string $opensAtCanary = null;

    public ?string $closesAtUtc = null;

    public ?string $closesAtCanary = null;

    public ?string $lastVoteAtUtc = null;

    public ?string $lastVoteAtCanary = null;

    public ?int $verificationRequests = null;

    public ?int $verificationFailures = null;

    public ?int $rateLimitedEvents = null;

    public ?int $flaggedEvents = null;

    public ?string $lastUpdatedAt = null;

    public ?string $lastUpdatedAtCanary = null;

    public ?string $refreshError = null;

    public bool $resultSchemaAvailable = false;

    public bool $finalResultSchemaAvailable = false;

    public ?string $popularResultStatus = null;

    public bool $popularResultPublished = false;

    public ?string $popularWinnerName = null;

    public ?string $popularWinnerTeam = null;

    public ?string $popularWinnerIsland = null;

    public ?string $popularPublishedAtCanary = null;

    public ?string $popularUnpublishedAtCanary = null;

    public bool $finalResultPublished = false;

    public ?string $finalWinnerName = null;

    public ?string $finalWinnerTeam = null;

    public ?string $finalWinnerIsland = null;

    public ?string $finalPublishedAtCanary = null;

    public ?int $finalWinnerProjectId = null;

    /** @var list<array{id: int, project_name: string}> */
    public array $finalWinnerOptions = [];

    public ?string $resultStatusMessage = null;

    public ?string $resultError = null;

    public function mount(VotingMetricsRepository $metrics): void
    {
        $this->isBeta = $this->context()->isBeta();
        $this->refresh($metrics);
    }

    public function refresh(VotingMetricsRepository $metrics): void
    {
        $this->authorizePanelAccess();

        try {
            $snapshot = $this->isBeta
                ? $metrics->snapshotForEvent($this->context()->eventKey)
                : $metrics->snapshot();
        } catch (ArchivedResultsUnavailable $exception) {
            $this->validVotes = null;
            $this->projectRows = [];
            $this->dataState = 'unavailable';
            $this->freshness = 'unavailable';
            $this->refreshError = $exception->getMessage();

            return;
        } catch (Throwable $exception) {
            report($exception);
            if (config('app.vota_results_read_only')) {
                $this->validVotes = null;
                $this->projectRows = [];
                $this->refreshError = ArchivedResultsUnavailable::MESSAGE;
            } else {
                $this->refreshError = $this->freshness === 'fresh' || $this->freshness === 'stale'
                    ? 'No se han podido actualizar los datos privados. Se conserva el último snapshot disponible.'
                    : 'No se han podido cargar los datos privados. Inténtalo de nuevo.';
            }
            $this->freshness = $this->validVotes === null ? 'unavailable' : 'stale';

            if ($this->validVotes === null) {
                $this->windowStatus = VotingWindowStatus::TemporaryError->value;
                $this->dataState = 'unavailable';
            }

            return;
        }

        $this->applySnapshot($snapshot);
        $this->refreshResults();
    }

    public function refreshManually(VotingMetricsRepository $metrics): void
    {
        $this->refresh($metrics);
        $this->dispatch('dashboard-manual-refresh-complete');
    }

    public function calculatePopularResult(CalculatePopularVoteResult $action): void
    {
        Gate::authorize('operate-voting');
        $this->resetResultFeedback();

        if (! $this->resultSchemaAvailable) {
            $this->resultError = 'La capa de resultados aún no está disponible.';

            return;
        }

        try {
            $result = $action->execute($this->currentWindow(), $this->currentActor());
            $this->resultStatusMessage = match ($result->status) {
                PopularVoteResultStatus::Decided => 'Resultado popular calculado. Hay un ganador técnico pendiente de publicación.',
                PopularVoteResultStatus::Tied => 'Resultado popular calculado. Hay empate y no se puede publicar un ganador.',
                PopularVoteResultStatus::Empty => 'Resultado popular calculado. No hay votos y no se puede publicar un ganador.',
            };
        } catch (PopularVoteResultCalculationException $exception) {
            $this->resultError = $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);
            $this->resultError = 'No se ha podido calcular el resultado popular.';
        }

        $this->refreshResults();
    }

    public function publishPopularResult(PublishPopularVoteResult $action): void
    {
        Gate::authorize('operate-voting');
        $this->resetResultFeedback();

        if (! $this->resultSchemaAvailable) {
            $this->resultError = 'La capa de resultados aún no está disponible.';

            return;
        }

        try {
            $result = $this->currentPopularResult();
            $action->execute($result, $this->currentActor());
            $this->resultStatusMessage = 'Resultado del voto popular publicado.';
        } catch (PopularVoteResultPublicationException $exception) {
            $this->resultError = $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);
            $this->resultError = 'No se ha podido publicar el resultado del voto popular.';
        }

        $this->refreshResults();
    }

    public function unpublishPopularResult(UnpublishPopularVoteResult $action): void
    {
        Gate::authorize('operate-voting');
        $this->resetResultFeedback();

        if (! $this->resultSchemaAvailable) {
            $this->resultError = 'La capa de resultados aún no está disponible.';

            return;
        }

        try {
            $action->execute($this->currentPopularResult(), $this->currentActor());
            $this->resultStatusMessage = 'Resultado del voto popular despublicado.';
        } catch (Throwable $exception) {
            report($exception);
            $this->resultError = 'No se ha podido despublicar el resultado del voto popular.';
        }

        $this->refreshResults();
    }

    public function publishFinalWinner(PublishFinalEventResult $action): void
    {
        Gate::authorize('operate-voting');
        $this->resetResultFeedback();

        if (! $this->finalResultSchemaAvailable) {
            $this->resultError = 'La capa del ganador del viaje a China aún no está disponible.';

            return;
        }

        try {
            $winnerId = $this->finalWinnerProjectId;

            if ($winnerId === null) {
                throw ValidationException::withMessages([
                    'finalWinnerProjectId' => 'Selecciona la candidatura ganadora definitiva.',
                ]);
            }

            $winner = Project::query()->published()->whereKey($winnerId)->firstOrFail();
            $window = $this->currentWindow();
            $popularResult = PopularVoteResult::query()
                ->where('voting_window_id', $window->id)
                ->first();
            $action->execute($window->event_key, $winner, $popularResult, $this->currentActor());
            $this->resultStatusMessage = 'Ganador del viaje a China publicado.';
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (FinalEventResultPublicationException $exception) {
            $this->resultError = $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);
            $this->resultError = 'No se ha podido publicar el ganador del viaje a China.';
        }

        $this->refreshResults();
    }

    public function unpublishFinalWinner(UnpublishFinalEventResult $action): void
    {
        Gate::authorize('operate-voting');
        $this->resetResultFeedback();

        if (! $this->finalResultSchemaAvailable) {
            $this->resultError = 'La capa del ganador del viaje a China aún no está disponible.';

            return;
        }

        try {
            $result = FinalEventResult::query()
                ->where('event_key', $this->currentWindow()->event_key)
                ->sole();
            $action->execute($result, $this->currentActor());
            $this->resultStatusMessage = 'Ganador del viaje a China despublicado.';
        } catch (Throwable $exception) {
            report($exception);
            $this->resultError = 'No se ha podido despublicar el ganador del viaje a China.';
        }

        $this->refreshResults();
    }

    public function render(): View
    {
        $this->authorizePanelAccess();

        return view(config('app.vota_results_read_only')
            ? 'livewire.admin.archived-results'
            : 'livewire.admin.dashboard');
    }

    private function applySnapshot(VotingMetricsSnapshot $snapshot): void
    {
        $rows = [];

        foreach ($snapshot->projects as $project) {
            $rows[] = [
                'display_order' => $project->displayOrder,
                'project_name' => $project->projectName,
                'team_name' => $project->teamName,
                'island' => $project->island,
                'valid_votes' => $project->validVotes,
                'percentage_tenths' => $project->percentageTenths,
                'is_published' => $project->isPublished,
            ];
        }

        $this->projectRows = $rows;
        $this->validVotes = $snapshot->totalValidVotes;
        $this->windowStatus = $snapshot->windowStatus->value;
        $this->dataState = $snapshot->totalValidVotes === 0 ? 'empty' : 'available';
        $this->freshness = 'fresh';
        $this->opensAtUtc = $snapshot->opensAtUtc?->toIso8601String();
        $this->opensAtCanary = $this->formatCanary($snapshot->opensAtUtc);
        $this->closesAtUtc = $snapshot->closesAtUtc?->toIso8601String();
        $this->closesAtCanary = $this->formatCanary($snapshot->closesAtUtc);
        $this->lastVoteAtUtc = $snapshot->lastVoteAtUtc?->toIso8601String();
        $this->lastVoteAtCanary = $this->formatCanary($snapshot->lastVoteAtUtc);
        $this->verificationRequests = $snapshot->verificationRequests;
        $this->verificationFailures = $snapshot->verificationFailures;
        $this->rateLimitedEvents = $snapshot->rateLimitedEvents;
        $this->flaggedEvents = $snapshot->flaggedEvents;
        $this->lastUpdatedAt = $snapshot->capturedAtUtc->toIso8601String();
        $this->lastUpdatedAtCanary = $this->formatCanary($snapshot->capturedAtUtc);
        $this->popularPublishedAtCanary = $this->formatCanary($snapshot->publishedAtUtc);
        $this->refreshError = null;
    }

    private function refreshResults(): void
    {
        if (config('app.vota_results_read_only')) {
            $this->finalWinnerName = null;
            $this->finalWinnerTeam = null;
            $this->finalWinnerIsland = null;

            if (Schema::hasTable('final_event_results')) {
                $final = FinalEventResult::query()
                    ->where('event_key', (string) config('voting.window.event_key'))
                    ->where('is_published', true)
                    ->whereNotNull('published_at')
                    ->first();

                if ($final instanceof FinalEventResult) {
                    $this->finalWinnerName = $final->project_name_snapshot;
                    $this->finalWinnerTeam = $final->team_name_snapshot;
                    $this->finalWinnerIsland = $final->island_snapshot;
                }
            }

            return;
        }

        $this->resultSchemaAvailable = Schema::hasTable('popular_vote_results');
        $this->finalResultSchemaAvailable = Schema::hasTable('final_event_results');
        $this->popularResultStatus = null;
        $this->popularResultPublished = false;
        $this->popularWinnerName = null;
        $this->popularWinnerTeam = null;
        $this->popularWinnerIsland = null;
        $this->popularPublishedAtCanary = null;
        $this->popularUnpublishedAtCanary = null;
        $this->finalResultPublished = false;
        $this->finalWinnerName = null;
        $this->finalWinnerTeam = null;
        $this->finalWinnerIsland = null;
        $this->finalPublishedAtCanary = null;

        if (! $this->resultSchemaAvailable) {
            $this->finalResultSchemaAvailable = false;
            $this->finalWinnerOptions = [];

            return;
        }

        try {
            $window = $this->currentWindow();
            $popular = PopularVoteResult::query()
                ->with(['winnerProject:id,project_name,team_name,island'])
                ->where('voting_window_id', $window->id)
                ->first();

            if ($popular instanceof PopularVoteResult) {
                $this->popularResultStatus = $popular->status->value;
                $this->popularResultPublished = $popular->is_published;
                $this->popularWinnerName = $popular->winnerProject?->project_name;
                $this->popularWinnerTeam = $popular->winnerProject?->team_name;
                $this->popularWinnerIsland = $popular->winnerProject?->island;
                $this->popularPublishedAtCanary = $this->formatCanary($popular->published_at);
                $this->popularUnpublishedAtCanary = $this->formatCanary($popular->unpublished_at);
            }

            if ($this->finalResultSchemaAvailable) {
                $final = FinalEventResult::query()
                    ->with(['winnerProject:id,project_name,team_name,island'])
                    ->where('event_key', $window->event_key)
                    ->first();

                if ($final instanceof FinalEventResult) {
                    $this->finalResultPublished = $final->is_published;
                    $this->finalWinnerName = $final->winnerProject->project_name;
                    $this->finalWinnerTeam = $final->winnerProject->team_name;
                    $this->finalWinnerIsland = $final->winnerProject->island;
                    $this->finalPublishedAtCanary = $this->formatCanary($final->published_at);
                }

                $this->finalWinnerOptions = [];

                foreach (Project::query()->published()->orderedForDisplay()->get(['id', 'project_name']) as $project) {
                    $this->finalWinnerOptions[] = [
                        'id' => $project->id,
                        'project_name' => $project->project_name,
                    ];
                }
            } else {
                $this->finalWinnerOptions = [];
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->resultSchemaAvailable = false;
            $this->finalResultSchemaAvailable = false;
            $this->finalWinnerOptions = [];
        }
    }

    private function currentWindow(): VotingWindow
    {
        return VotingWindow::query()
            ->where('event_key', $this->context()->eventKey)
            ->sole();
    }

    protected function context(): VotingContext
    {
        return VotingContext::real();
    }

    private function authorizePanelAccess(): void
    {
        Gate::authorize($this->context()->isBeta() ? 'operate-voting' : 'access-admin');
    }

    private function currentPopularResult(): PopularVoteResult
    {
        return PopularVoteResult::query()
            ->where('voting_window_id', $this->currentWindow()->id)
            ->sole();
    }

    private function currentActor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            Gate::authorize('access-admin');
        }

        return $actor;
    }

    private function resetResultFeedback(): void
    {
        $this->resultStatusMessage = null;
        $this->resultError = null;
    }

    private function formatCanary(?CarbonImmutable $instant): ?string
    {
        return $instant?->setTimezone('Atlantic/Canary')->translatedFormat('d/m/Y · H:i');
    }
}
