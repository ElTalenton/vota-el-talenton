<?php

use App\Enums\PopularVoteResultStatus;
use App\Models\PopularVoteResult;
use App\Models\Project;
use App\Models\User;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Beta\BetaVotingLifecycle;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\RequestVerificationStatus;
use App\Voting\Verification\VerifyVotingCode;
use App\Voting\Verification\VerifyVotingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

it('resets only the fixed beta voting window and leaves the real window unchanged', function () {
    $real = betaLifecycleWindow('talenton-2026');
    $beta = betaLifecycleWindow('talenton-2026-beta');
    $realVerification = betaLifecycleVerification($real, str_repeat('a', 64));
    $betaVerification = betaLifecycleVerification($beta, str_repeat('b', 64));
    Vote::query()->create([
        'voting_window_id' => $real->id,
        'project_id' => Project::factory()->create()->id,
        'voter_identity_hash' => str_repeat('a', 64),
        'verification_id' => $realVerification->id,
    ]);
    Vote::query()->create([
        'voting_window_id' => $beta->id,
        'project_id' => Project::factory()->create()->id,
        'voter_identity_hash' => str_repeat('b', 64),
        'verification_id' => $betaVerification->id,
    ]);
    $actor = User::factory()->create();
    $realResult = PopularVoteResult::query()->create([
        'voting_window_id' => $real->id,
        'status' => PopularVoteResultStatus::Empty,
        'total_valid_votes' => 0,
        'window_closed_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'computed_at' => CarbonImmutable::parse('2026-08-13 20:01:00 UTC'),
        'computed_by_user_id' => $actor->id,
        'is_published' => false,
    ]);

    app(BetaVotingLifecycle::class)->reset();

    expect(Vote::query()->where('voting_window_id', $real->id)->count())->toBe(1)
        ->and(Vote::query()->where('voting_window_id', $beta->id)->count())->toBe(0)
        ->and(VoteVerification::query()->where('voting_window_id', $real->id)->count())->toBe(1)
        ->and(VoteVerification::query()->where('voting_window_id', $beta->id)->count())->toBe(0)
        ->and(PopularVoteResult::query()->whereKey($realResult->id)->exists())->toBeTrue()
        ->and($real->fresh()->event_key)->toBe('talenton-2026')
        ->and($beta->fresh()->event_key)->toBe('talenton-2026-beta');
});

it('refuses to reset any window other than the fixed beta event key', function () {
    $real = betaLifecycleWindow('talenton-2026');

    expect(fn () => app(BetaVotingLifecycle::class)->resetWindow($real))
        ->toThrow(LogicException::class, 'Only talenton-2026-beta can be reset.');
});

it('requires an explicit beta-only acknowledgement before the reset command can mutate data', function () {
    $beta = betaLifecycleWindow('talenton-2026-beta');
    betaLifecycleVerification($beta, str_repeat('c', 64));

    expect(Artisan::call('voting:reset-beta'))->toBe(1)
        ->and(VoteVerification::query()->where('voting_window_id', $beta->id)->count())->toBe(1)
        ->and(Artisan::call('voting:reset-beta', ['--confirm-beta-reset' => true]))->toBe(0)
        ->and(VoteVerification::query()->where('voting_window_id', $beta->id)->count())->toBe(0);
});

it('keeps the same email verification flow and its request quota isolated by window', function () {
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
    ]);
    $real = betaLifecycleWindow('talenton-2026');
    $beta = betaLifecycleWindow('talenton-2026-beta');
    $requestCode = app(RequestVerificationCode::class);
    $betaResult = $requestCode->execute(
        $beta,
        'same-email@example.test',
    );
    $realResult = $requestCode->execute(
        $real,
        'same-email@example.test',
    );

    expect($betaResult->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($realResult->status)->toBe(RequestVerificationStatus::Accepted)
        ->and(VoteVerification::query()->where('voting_window_id', $beta->id)->count())->toBe(1)
        ->and(VoteVerification::query()->where('voting_window_id', $real->id)->count())->toBe(1);
});

it('does not allow a beta flow token to satisfy the real verification flow', function () {
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $real = betaLifecycleWindow('talenton-2026');
    $beta = betaLifecycleWindow('talenton-2026-beta');
    $request = app(RequestVerificationCode::class)->execute(
        $beta,
        'beta-token@example.test',
    );
    $code = app(LocalVerificationCodeSender::class)->peek((string) $request->publicId);

    $result = app(VerifyVotingCode::class)->execute(
        $real,
        (string) $request->publicId,
        (string) $request->flowToken,
        (string) $code,
    );

    expect($request->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($result->status)->toBe(VerifyVotingStatus::SessionExpired)
        ->and(VoteVerification::query()->where('voting_window_id', $real->id)->count())->toBe(0)
        ->and(VoteVerification::query()->where('voting_window_id', $beta->id)->count())->toBe(1);
});

function betaLifecycleWindow(string $eventKey): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $eventKey,
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function betaLifecycleVerification(VotingWindow $window, string $emailHash): VoteVerification
{
    return VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $emailHash,
        'expires_at' => CarbonImmutable::parse('2026-08-13 18:10:00 UTC'),
        'last_sent_at' => CarbonImmutable::parse('2026-08-13 18:00:00 UTC'),
    ]);
}
