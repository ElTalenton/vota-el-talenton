<?php

use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\VerificationCodeSender;
use App\Voting\Verification\VerifyVotingCode;
use App\Voting\Verification\VerifyVotingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('v', 32)),
        'voting.identity_key' => 'verify-test-identity-key',
        'voting.rate_limits.request_email' => ['max_attempts' => 50, 'decay_minutes' => 15],
        'voting.rate_limits.verify_email' => ['max_attempts' => 10, 'decay_minutes' => 15],
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('verifies a valid code but does not cast a vote', function () {
    [$window, $flow, $code] = verifyTaskThreeFlow('valid@example.com');

    $result = app(VerifyVotingCode::class)->execute(
        $window,
        $flow->publicId,
        $flow->flowToken,
        $code,
    );

    expect($result->status)->toBe(VerifyVotingStatus::Verified)
        ->and(VoteVerification::query()->where('public_id', $flow->publicId)->value('verified_at'))->not->toBeNull()
        ->and(Vote::query()->count())->toBe(0);
});

it('returns the safe closed-window outcome for an otherwise valid code after close', function () {
    $window = verifyWindow('closed-verify-window');
    $window->forceFill(['closes_at' => CarbonImmutable::parse('2026-08-13 18:01:00 UTC')])->save();
    [$window, $flow, $code] = verifyTaskThreeFlow('closed-verify@example.com', $window);
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');

    $result = app(VerifyVotingCode::class)->execute(
        $window,
        $flow->publicId,
        $flow->flowToken,
        $code,
    );

    expect($result->status)->toBe(VerifyVotingStatus::WindowUnavailable)
        ->and(VoteVerification::query()->where('public_id', $flow->publicId)->value('verified_at'))->toBeNull();
});

it('minimizes and releases a verification after mailbox proof finds an existing vote', function () {
    [$window, $flow, $code] = verifyTaskThreeFlow('duplicate-minimize@example.com');
    $verification = VoteVerification::query()->where('public_id', $flow->publicId)->sole();
    $projectId = verifyTaskThreeProjectId();

    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $projectId,
        'voter_identity_hash' => $verification->email_hash,
        'verification_id' => $verification->id,
    ]);

    $result = app(VerifyVotingCode::class)->execute(
        $window,
        $flow->publicId,
        $flow->flowToken,
        $code,
    );

    expect($result->status)->toBe(VerifyVotingStatus::AlreadyVoted)
        ->and($verification->fresh()->active_slot)->toBeNull()
        ->and($verification->fresh()->email_encrypted)->toBeNull()
        ->and($verification->fresh()->flow_token_hash)->toBeNull()
        ->and($verification->fresh()->code_hash)->toBeNull()
        ->and($verification->fresh()->ip_hash)->toBeNull();
});

it('rejects wrong and expired codes and counts each wrong attempt once', function () {
    [$window, $flow] = verifyTaskThreeFlow('wrong@example.com');

    $wrong = app(VerifyVotingCode::class)->execute($window, $flow->publicId, $flow->flowToken, '999999');
    expect($wrong->status)->toBe(VerifyVotingStatus::InvalidCode)
        ->and(VoteVerification::query()->where('public_id', $flow->publicId)->value('attempt_count'))->toBe(1);

    CarbonImmutable::setTestNow('2026-08-13 18:10:00 UTC');
    $expired = app(VerifyVotingCode::class)->execute($window, $flow->publicId, $flow->flowToken, '999999');
    expect($expired->status)->toBe(VerifyVotingStatus::Expired);
});

it('atomically exhausts the fifth wrong attempt and never increments a sixth', function () {
    [$window, $flow] = verifyTaskThreeFlow('attempts@example.com');

    foreach (range(1, 4) as $attempt) {
        expect(app(VerifyVotingCode::class)->execute(
            $window,
            $flow->publicId,
            $flow->flowToken,
            '999999',
        )->status)->toBe(VerifyVotingStatus::InvalidCode);
    }

    expect(app(VerifyVotingCode::class)->execute(
        $window,
        $flow->publicId,
        $flow->flowToken,
        '999999',
    )->status)->toBe(VerifyVotingStatus::AttemptsExhausted)
        ->and(app(VerifyVotingCode::class)->execute(
            $window,
            $flow->publicId,
            $flow->flowToken,
            '000000',
        )->status)->toBe(VerifyVotingStatus::AttemptsExhausted)
        ->and(VoteVerification::query()->where('public_id', $flow->publicId)->value('attempt_count'))->toBe(5)
        ->and(VoteVerification::query()->where('public_id', $flow->publicId)->value('code_hash'))->toBeNull();
});

it('invalidates an old code on resend and accepts only the newer generation', function () {
    [$window, $flow, $oldCode] = verifyTaskThreeFlow('generation@example.com');
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $resent = verifyRequestAction($window, 'generation@example.com', $flow->publicId, $flow->flowToken);
    $newCode = app(LocalVerificationCodeSender::class)->peek($flow->publicId);

    expect(app(VerifyVotingCode::class)->execute($window, $flow->publicId, $flow->flowToken, $oldCode)->status)
        ->toBe(VerifyVotingStatus::InvalidCode)
        ->and(app(VerifyVotingCode::class)->execute($window, $resent->publicId, $resent->flowToken, (string) $newCode)->status)
        ->toBe(VerifyVotingStatus::Verified);
});

it('reveals an existing vote only after valid mailbox proof', function () {
    [$window, $firstFlow] = verifyTaskThreeFlow('duplicate@example.com');
    $firstVerification = VoteVerification::query()->where('public_id', $firstFlow->publicId)->sole();
    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => verifyTaskThreeProjectId(),
        'voter_identity_hash' => $firstVerification->email_hash,
        'verification_id' => $firstVerification->id,
    ]);
    $firstVerification->forceFill([
        'verified_at' => now()->subSecond(),
        'used_at' => now(),
        'active_slot' => null,
        'email_encrypted' => null,
        'code_hash' => null,
        'ip_hash' => null,
    ])->save();
    $secondFlow = verifyRequestAction($window, 'duplicate@example.com');
    $code = app(LocalVerificationCodeSender::class)->peek($secondFlow->publicId);

    expect(app(VerifyVotingCode::class)->execute($window, $secondFlow->publicId, $secondFlow->flowToken, '999999')->status)
        ->toBe(VerifyVotingStatus::InvalidCode)
        ->and(app(VerifyVotingCode::class)->execute($window, $secondFlow->publicId, $secondFlow->flowToken, (string) $code)->status)
        ->toBe(VerifyVotingStatus::AlreadyVoted);
});

it('limits incorrect codes by the verified email flow', function () {
    config(['voting.rate_limits.verify_email' => ['max_attempts' => 2, 'decay_minutes' => 15]]);
    [$window, $flow] = verifyTaskThreeFlow('verify-limit@example.com');

    foreach (range(1, 2) as $attempt) {
        expect(app(VerifyVotingCode::class)->execute($window, $flow->publicId, $flow->flowToken, '999999')->status)
            ->toBe(VerifyVotingStatus::InvalidCode);
    }
    expect(app(VerifyVotingCode::class)->execute($window, $flow->publicId, $flow->flowToken, '999999')->status)
        ->toBe(VerifyVotingStatus::RateLimited);

    foreach (range(1, 3) as $attempt) {
        [$sharedWindow, $sharedFlow] = verifyTaskThreeFlow("shared-verify-{$attempt}@example.com", $window);
        expect(app(VerifyVotingCode::class)->execute($sharedWindow, $sharedFlow->publicId, $sharedFlow->flowToken, '999999')->status)
            ->toBe(VerifyVotingStatus::InvalidCode);
    }
});

it('rejects an otherwise valid flow against a different exact voting window', function () {
    [$window, $flow, $code] = verifyTaskThreeFlow('exact-window@example.com');
    $other = verifyWindow('other-verify-window');

    expect(app(VerifyVotingCode::class)->execute($other, $flow->publicId, $flow->flowToken, $code)->status)
        ->toBe(VerifyVotingStatus::SessionExpired);
});

it('records only allowlisted scalar security data without clear email code or ip', function () {
    [$window, $flow] = verifyTaskThreeFlow('sentinel-private@example.com');
    app(VerifyVotingCode::class)->execute($window, $flow->publicId, $flow->flowToken, '123456');

    $serialized = SecurityEvent::query()->get()->map(fn (SecurityEvent $event): string => json_encode($event->getAttributes()) ?: '')->implode('');

    expect($serialized)
        ->not->toContain('sentinel-private@example.com')
        ->not->toContain('123456')
        ->not->toContain('203.0.113.250');
});

function verifyTaskThreeFlow(string $email, ?VotingWindow $window = null): array
{
    $window ??= verifyWindow();
    $flow = verifyRequestAction($window, $email);

    return [$window, $flow, (string) app(LocalVerificationCodeSender::class)->peek($flow->publicId)];
}

function verifyRequestAction(VotingWindow $window, string $email, ?string $publicId = null, ?string $flowToken = null)
{
    return app(RequestVerificationCode::class)->execute($window, $email, $publicId, $flowToken);
}

function verifyWindow(string $event = 'verify-window'): VotingWindow
{
    return VotingWindow::query()->firstOrCreate(['event_key' => $event], [
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function verifyTaskThreeProjectId(): int
{
    return DB::table('projects')->insertGetId([
        'slug' => 'verify-task-three-project', 'team_name' => 'Team', 'project_name' => 'Project',
        'island' => 'Tenerife', 'summary' => 'Summary', 'description' => 'Description',
        'display_order' => 1, 'media_state' => 'none', 'is_fictitious' => true,
        'is_published' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}
