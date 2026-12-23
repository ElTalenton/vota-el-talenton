<?php

namespace App\Voting\Results;

use App\Models\FinalEventResult;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class UnpublishFinalEventResult
{
    public function __construct(private readonly ResultPublicationAuditor $auditor) {}

    public function execute(FinalEventResult $result, User $actor): FinalEventResult
    {
        return DB::transaction(function () use ($result, $actor): FinalEventResult {
            $lockedResult = FinalEventResult::query()
                ->whereKey($result->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedResult->is_published) {
                return $lockedResult;
            }

            $lockedResult->forceFill([
                'is_published' => false,
                'unpublished_at' => CarbonImmutable::now('UTC'),
                'unpublished_by_user_id' => $actor->id,
            ])->save();
            $this->auditor->recordFinal($lockedResult, 'unpublished', $actor->id);

            return $lockedResult->fresh();
        }, 3);
    }
}
