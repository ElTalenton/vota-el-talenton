<?php

namespace App\Livewire\Admin;

use App\Models\EventRegistration;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app', ['title' => 'Inscripciones | El Talentón 2026'])]
class RegistrationsPanel extends Component
{
    public string $search = '';

    public string $dataState = 'empty';

    public ?string $loadError = null;

    public function mount(): void
    {
        Gate::authorize('operate-voting');
    }

    public function updatedSearch(): void
    {
        Gate::authorize('operate-voting');
    }

    public function deleteRegistration(int $id): void
    {
        Gate::authorize('operate-voting');

        $this->query()->where('id', $id)->delete();
    }

    public function render(): View
    {
        Gate::authorize('operate-voting');

        try {
            $allRegistrations = $this->query()->get();
            $registrations = $this->filtered($allRegistrations);
            $this->loadError = null;
            $this->dataState = $registrations->isEmpty() ? 'empty' : 'data';
        } catch (Throwable $exception) {
            report($exception);
            $this->dataState = 'error';
            $this->loadError = 'No se han podido cargar las inscripciones.';
            $allRegistrations = new Collection;
            $registrations = new Collection;
        }

        return view('livewire.admin.registrations-panel', [
            'registrations' => $registrations,
            'totalRegistrations' => $allRegistrations->count(),
            'lastRegistrationAt' => $allRegistrations->first()?->created_at,
        ]);
    }

    /**
     * @return Builder<EventRegistration>
     */
    private function query(): Builder
    {
        return EventRegistration::query()
            ->where('event_key', (string) config('registration.event.key'))
            ->orderByDesc('created_at');
    }

    /**
     * Filtered in PHP rather than via SQL LOWER(), which is ASCII-only on
     * SQLite/PostgreSQL and would miss accented names (e.g. "José") when
     * searched in lowercase.
     *
     * @param  Collection<int, EventRegistration>  $registrations
     * @return Collection<int, EventRegistration>
     */
    private function filtered(Collection $registrations): Collection
    {
        $term = mb_strtolower(trim($this->search), 'UTF-8');

        if ($term === '') {
            return $registrations;
        }

        return $registrations->filter(
            fn (EventRegistration $registration): bool => str_contains(mb_strtolower($registration->full_name, 'UTF-8'), $term)
                || str_contains(mb_strtolower($registration->email, 'UTF-8'), $term)
                || str_contains(mb_strtolower($registration->phone, 'UTF-8'), $term),
        )->values();
    }
}
