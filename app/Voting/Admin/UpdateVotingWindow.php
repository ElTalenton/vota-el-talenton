<?php

namespace App\Voting\Admin;

use App\Enums\VotingWindowStatus;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Verification\SecurityEventRecorder;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class UpdateVotingWindow
{
    public function __construct(
        private CanaryLocalDateTime $dateTime,
        private SecurityEventRecorder $events,
        private VotingWindowService $windowService,
    ) {}

    public function execute(
        User $actor,
        ?string $opensAtLocal,
        ?string $closesAtLocal,
    ): VotingWindow {
        Gate::forUser($actor)->authorize('access-admin');
        $opensAtLocal = $this->normalizeBlank($opensAtLocal);
        $closesAtLocal = $this->normalizeBlank($closesAtLocal);
        $this->resolveAndValidate($opensAtLocal, $closesAtLocal);

        return DB::transaction(function () use ($actor, $opensAtLocal, $closesAtLocal): VotingWindow {
            $window = VotingWindow::query()
                ->where('event_key', (string) config('voting.window.event_key'))
                ->lockForUpdate()
                ->sole();
            [$opensAtUtc, $closesAtUtc] = $this->resolveAndValidate($opensAtLocal, $closesAtLocal);
            $this->assertClosedSnapshotIsNotReopened($window, $opensAtUtc, $closesAtUtc);

            $window->forceFill([
                'opens_at' => $opensAtUtc,
                'closes_at' => $closesAtUtc,
                'timezone' => CanaryLocalDateTime::TIMEZONE,
            ])->save();
            $this->events->recordWindowUpdated($window, $actor->id);

            return $window->fresh();
        }, 3);
    }

    private function assertClosedSnapshotIsNotReopened(
        VotingWindow $window,
        ?CarbonImmutable $opensAtUtc,
        ?CarbonImmutable $closesAtUtc,
    ): void {
        $now = CarbonImmutable::now('UTC');

        if ($this->windowService->status($window, $now) !== VotingWindowStatus::Closed) {
            return;
        }

        $proposed = clone $window;
        $proposed->forceFill([
            'opens_at' => $opensAtUtc,
            'closes_at' => $closesAtUtc,
        ]);

        if (
            $this->windowService->status($proposed, $now) !== VotingWindowStatus::Closed
            && Schema::hasTable('popular_vote_results')
            && DB::table('popular_vote_results')->where('voting_window_id', $window->id)->exists()
        ) {
            throw ValidationException::withMessages([
                'closesAtLocal' => 'No se puede reabrir una ventana cerrada con un resultado popular calculado.',
            ]);
        }
    }

    private function normalizeBlank(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /** @return array{CarbonImmutable|null, CarbonImmutable|null} */
    private function resolveAndValidate(?string $opensAtLocal, ?string $closesAtLocal): array
    {
        if ($opensAtLocal === null && $closesAtLocal !== null) {
            throw ValidationException::withMessages([
                'opensAtLocal' => 'Configura una apertura antes de indicar el cierre.',
            ]);
        }

        try {
            $opensAtUtc = $opensAtLocal === null ? null : $this->dateTime->resolve($opensAtLocal);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['opensAtLocal' => $exception->getMessage()]);
        }

        try {
            $closesAtUtc = $closesAtLocal === null ? null : $this->dateTime->resolve($closesAtLocal);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['closesAtLocal' => $exception->getMessage()]);
        }

        if ($opensAtUtc !== null && $closesAtUtc !== null && $closesAtUtc->lessThanOrEqualTo($opensAtUtc)) {
            throw ValidationException::withMessages([
                'closesAtLocal' => 'El cierre debe ser posterior a la apertura.',
            ]);
        }

        return [$opensAtUtc, $closesAtUtc];
    }
}
