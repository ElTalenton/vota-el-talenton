<?php

namespace App\Console\Commands;

use App\Voting\Beta\BetaVotingLifecycle;
use Illuminate\Console\Command;

final class ResetBetaVoting extends Command
{
    protected $signature = 'voting:reset-beta {--confirm-beta-reset : Required acknowledgement for the fixed beta-only reset}';

    protected $description = 'Reset vote, verification and security-event data for talenton-2026-beta only.';

    public function handle(BetaVotingLifecycle $lifecycle): int
    {
        if (! $this->option('confirm-beta-reset')) {
            $this->error('Pass --confirm-beta-reset to reset the fixed beta window.');

            return self::FAILURE;
        }

        $lifecycle->reset();
        $this->info('The fixed beta voting data was reset.');

        return self::SUCCESS;
    }
}
