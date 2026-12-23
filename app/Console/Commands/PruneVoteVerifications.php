<?php

namespace App\Console\Commands;

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\VoteVerification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class PruneVoteVerifications extends Command
{
    protected $signature = 'voting:prune-verifications';

    protected $description = 'Minimize expired voting verification capabilities and prune retained security events.';

    public function handle(): int
    {
        $now = CarbonImmutable::now('UTC');
        $pendingCutoff = $now->subHours((int) config('voting.retention.expired_pending_grace_hours', 24));
        $consumedCutoff = $now->subDays((int) config('voting.retention.consumed_tombstone_days', 7));
        $chunkSize = max(1, (int) config('voting.retention.chunk_size', 100));

        VoteVerification::query()
            ->where(function ($query) use ($pendingCutoff, $consumedCutoff, $now): void {
                $query->where(function ($pending) use ($pendingCutoff): void {
                    $pending->whereNull('verified_at')
                        ->whereNull('used_at')
                        ->where('expires_at', '<=', $pendingCutoff);
                })->orWhere(function ($verified) use ($now): void {
                    $verified->whereNotNull('verified_at')
                        ->whereNull('used_at')
                        ->where('expires_at', '<=', $now);
                })->orWhere(function ($consumed) use ($consumedCutoff): void {
                    $consumed->whereNotNull('used_at')->where('used_at', '<=', $consumedCutoff);
                });
            })
            ->where(function ($query): void {
                $query->whereNotNull('email_encrypted')
                    ->orWhereNotNull('flow_token_hash')
                    ->orWhereNotNull('code_hash')
                    ->orWhereNotNull('ip_hash')
                    ->orWhereNotNull('active_slot');
            })
            ->select(['id', 'public_id'])
            ->orderBy('id')
            ->chunkById($chunkSize, function ($rows) use ($now, $pendingCutoff, $consumedCutoff): void {
                foreach ($rows as $candidate) {
                    $lock = Cache::lock('voting:delivery:'.hash('sha256', (string) $candidate->public_id), 20);

                    if (! $lock->get()) {
                        continue;
                    }

                    try {
                        DB::transaction(function () use ($candidate, $now, $pendingCutoff, $consumedCutoff): void {
                            $verification = VoteVerification::query()
                                ->whereKey($candidate->id)
                                ->lockForUpdate()
                                ->first();

                            if (! $verification instanceof VoteVerification || ! $this->shouldMinimize(
                                $verification,
                                $now,
                                $pendingCutoff,
                                $consumedCutoff,
                            )) {
                                return;
                            }

                            $verification->forceFill([
                                'email_encrypted' => null,
                                'flow_token_hash' => null,
                                'code_hash' => null,
                                'ip_hash' => null,
                                'active_slot' => null,
                                'delivery_claim_token' => null,
                                'delivery_claimed_at' => null,
                            ])->save();
                        });
                    } finally {
                        $lock->release();
                    }
                }
            });

        $failedCutoff = $now->subDays((int) config('voting.retention.failed_event_days', 7));
        $eventCutoff = $now->subDays((int) config('voting.retention.security_event_days', 30));

        SecurityEvent::query()
            ->where('event_type', SecurityEventType::VerificationFailed)
            ->where('created_at', '<=', $failedCutoff)
            ->delete();

        SecurityEvent::query()
            ->where('created_at', '<=', $eventCutoff)
            ->delete();

        return self::SUCCESS;
    }

    private function shouldMinimize(
        VoteVerification $verification,
        CarbonImmutable $now,
        CarbonImmutable $pendingCutoff,
        CarbonImmutable $consumedCutoff,
    ): bool {
        if ($verification->used_at !== null) {
            return $verification->used_at->lessThanOrEqualTo($consumedCutoff);
        }

        if ($verification->verified_at !== null) {
            return $verification->expires_at->lessThanOrEqualTo($now);
        }

        return $verification->expires_at->lessThanOrEqualTo($pendingCutoff);
    }
}
