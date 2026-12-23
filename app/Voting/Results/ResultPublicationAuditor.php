<?php

namespace App\Voting\Results;

use App\Models\FinalEventResult;
use App\Models\PopularVoteResult;
use App\Models\ResultPublicationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

final class ResultPublicationAuditor
{
    public function recordPopular(PopularVoteResult $result, string $action, int $actorUserId): void
    {
        if (! Schema::hasTable('result_publication_audits')) {
            return;
        }

        ResultPublicationAudit::query()->create([
            'popular_vote_result_id' => $result->id,
            'action' => $action,
            'actor_user_id' => $actorUserId,
            'occurred_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    public function recordFinal(FinalEventResult $result, string $action, int $actorUserId): void
    {
        ResultPublicationAudit::query()->create([
            'final_event_result_id' => $result->id,
            'action' => $action,
            'actor_user_id' => $actorUserId,
            'occurred_at' => CarbonImmutable::now('UTC'),
        ]);
    }
}
