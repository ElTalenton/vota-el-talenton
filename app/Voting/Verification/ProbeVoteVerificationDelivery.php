<?php

namespace App\Voting\Verification;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProbeVoteVerificationDelivery implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue((string) config('voting.delivery.queue', 'verification-mail'));
        $this->afterCommit();
    }

    public function handle(): void {}
}
