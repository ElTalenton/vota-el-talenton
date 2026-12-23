<?php

namespace App\Livewire\Admin;

use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Admin\CanaryLocalDateTime;
use App\Voting\Admin\UpdateVotingWindow;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Throwable;

class VotingWindowForm extends Component
{
    public ?string $opensAtLocal = null;

    public ?string $closesAtLocal = null;

    public ?string $statusMessage = null;

    public ?string $saveError = null;

    public function mount(CanaryLocalDateTime $dateTime): void
    {
        Gate::authorize('operate-voting');

        try {
            $window = VotingWindow::query()
                ->where('event_key', (string) config('voting.window.event_key'))
                ->sole();
            $this->opensAtLocal = $dateTime->format($window->opens_at);
            $this->closesAtLocal = $dateTime->format($window->closes_at);
        } catch (Throwable $exception) {
            report($exception);
            $this->saveError = 'No se ha podido cargar la configuración de la ventana.';
        }
    }

    public function save(UpdateVotingWindow $action, CanaryLocalDateTime $dateTime): void
    {
        Gate::authorize('operate-voting');
        $this->statusMessage = null;
        $this->saveError = null;

        try {
            $actor = auth()->user();

            if (! $actor instanceof User) {
                Gate::authorize('access-admin');
            }

            $window = $action->execute($actor, $this->opensAtLocal, $this->closesAtLocal);
            $this->opensAtLocal = $dateTime->format($window->opens_at);
            $this->closesAtLocal = $dateTime->format($window->closes_at);
            $this->statusMessage = 'Ventana actualizada. Las horas se guardaron en UTC.';
        } catch (ValidationException $exception) {
            $field = array_key_first($exception->errors());
            $target = match ($field) {
                'opensAtLocal' => 'opens-at-local',
                'closesAtLocal' => 'closes-at-local',
                default => null,
            };

            if ($target !== null) {
                $this->dispatch('voting-window-validation-failed', target: $target);
            }

            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            $this->saveError = 'No se ha podido actualizar la ventana. Inténtalo de nuevo.';
        }
    }

    public function render(): View
    {
        Gate::authorize('operate-voting');

        return view('livewire.admin.voting-window-form');
    }
}
