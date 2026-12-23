<?php

namespace App\Voting\Beta;

use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;

/**
 * Deliberately fixed beta-only lifecycle. There is no event-key argument, so a
 * normal administrative path cannot accidentally target the live event.
 */
final class BetaVotingLifecycle
{
    public const EVENT_KEY = 'talenton-2026-beta';

    public function provision(?CarbonImmutable $opensAt = null, ?CarbonImmutable $closesAt = null): VotingWindow
    {
        return DB::transaction(function () use ($opensAt, $closesAt): VotingWindow {
            $window = VotingWindow::query()
                ->where('event_key', self::EVENT_KEY)
                ->lockForUpdate()
                ->first();

            if ($window instanceof VotingWindow) {
                return $window;
            }

            return VotingWindow::query()->create([
                'event_key' => self::EVENT_KEY,
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
                'timezone' => 'Atlantic/Canary',
            ]);
        }, 3);
    }

    public function open(VotingWindow $window, CarbonImmutable $opensAt, ?CarbonImmutable $closesAt): VotingWindow
    {
        $this->assertBeta($window);

        return DB::transaction(function () use ($window, $opensAt, $closesAt): VotingWindow {
            $locked = VotingWindow::query()->whereKey($window->id)->lockForUpdate()->firstOrFail();
            $this->assertBeta($locked);
            $locked->forceFill(['opens_at' => $opensAt, 'closes_at' => $closesAt])->save();

            return $locked->fresh();
        }, 3);
    }

    public function close(VotingWindow $window, CarbonImmutable $closesAt): VotingWindow
    {
        $this->assertBeta($window);

        return DB::transaction(function () use ($window, $closesAt): VotingWindow {
            $locked = VotingWindow::query()->whereKey($window->id)->lockForUpdate()->firstOrFail();
            $this->assertBeta($locked);
            $locked->forceFill(['closes_at' => $closesAt])->save();

            return $locked->fresh();
        }, 3);
    }

    public function reset(): void
    {
        $window = VotingWindow::query()->where('event_key', self::EVENT_KEY)->first();

        if (! $window instanceof VotingWindow) {
            throw new RuntimeException('The beta voting window has not been provisioned.');
        }

        $this->resetWindow($window);
    }

    public function resetWindow(VotingWindow $window): void
    {
        $this->assertBeta($window);

        DB::transaction(function () use ($window): void {
            $locked = VotingWindow::query()->whereKey($window->id)->lockForUpdate()->firstOrFail();
            $this->assertBeta($locked);

            $this->guardImmutableResults($locked);

            DB::table('votes')->where('voting_window_id', $locked->id)->delete();
            DB::table('vote_verifications')->where('voting_window_id', $locked->id)->delete();
            DB::table('security_events')->where('voting_window_id', $locked->id)->delete();
        }, 3);
    }

    private function assertBeta(VotingWindow $window): void
    {
        if ($window->event_key !== self::EVENT_KEY) {
            throw new LogicException('Only talenton-2026-beta can be reset.');
        }
    }

    private function guardImmutableResults(VotingWindow $window): void
    {
        if (
            (Schema::hasTable('popular_vote_results')
                && DB::table('popular_vote_results')->where('voting_window_id', $window->id)->exists())
            || (Schema::hasTable('final_event_results')
                && DB::table('final_event_results')->where('event_key', self::EVENT_KEY)->exists())
        ) {
            throw new LogicException('Beta reset refuses to delete immutable result history.');
        }
    }
}
