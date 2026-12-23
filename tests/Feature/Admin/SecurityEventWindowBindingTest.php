<?php

use App\Enums\SecurityEventType;
use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\VotingWindow;
use App\Voting\Casting\CastVote;
use App\Voting\Casting\CastVoteStatus;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\NeutralVerificationControls;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\VerificationCodeSender;
use App\Voting\Verification\VerifyVotingCode;
use App\Voting\Verification\VerifyVotingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('5', 32)),
        'voting.identity_key' => 'task-five-security-event-key',
        'voting.rate_limits.request_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
        'voting.rate_limits.verify_email' => ['max_attempts' => 20, 'decay_minutes' => 15],
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('adds exact-window and nullable admin-actor context to minimal security events', function () {
    expect(Schema::hasColumns('security_events', ['voting_window_id', 'actor_user_id']))->toBeTrue();

    $window = taskFiveSecurityWindow();
    $event = SecurityEvent::query()->create([
        'voting_window_id' => $window->id,
        'event_type' => SecurityEventType::VerificationRequested,
    ]);

    expect($event->fresh()->votingWindow->is($window))->toBeTrue()
        ->and($window->fresh()->securityEvents->sole()->is($event))->toBeTrue()
        ->and($event->fresh()->actor_user_id)->toBeNull();
});

it('binds request limit verify and cast events to the exact voting window', function () {
    $window = taskFiveSecurityWindow();
    $project = Project::factory()->create(['display_order' => 1]);
    $flow = app(RequestVerificationCode::class)->execute(
        $window,
        'window-bound@example.test',
    );
    $code = app(LocalVerificationCodeSender::class)->peek($flow->publicId);

    app(RequestVerificationCode::class)->execute(
        $window,
        'window-bound@example.test',
    );
    $invalid = app(VerifyVotingCode::class)->execute(
        $window,
        (string) $flow->publicId,
        (string) $flow->flowToken,
        '999999',
    );
    $verified = app(VerifyVotingCode::class)->execute(
        $window,
        (string) $flow->publicId,
        (string) $flow->flowToken,
        (string) $code,
    );
    $cast = app(CastVote::class)->execute(
        $window,
        $project->slug,
        (string) $flow->publicId,
        (string) $flow->flowToken,
    );

    expect($invalid->status)->toBe(VerifyVotingStatus::InvalidCode)
        ->and($verified->status)->toBe(VerifyVotingStatus::Verified)
        ->and($cast->status)->toBe(CastVoteStatus::Recorded)
        ->and(SecurityEvent::query()->count())->toBeGreaterThanOrEqual(5)
        ->and(SecurityEvent::query()->whereNull('voting_window_id')->count())->toBe(0)
        ->and(SecurityEvent::query()->where('voting_window_id', '!=', $window->id)->count())->toBe(0)
        ->and(SecurityEvent::query()->pluck('event_type')->all())->toContain(
            SecurityEventType::VerificationRequested,
            SecurityEventType::RateLimited,
            SecurityEventType::VerificationFailed,
            SecurityEventType::VerificationSucceeded,
            SecurityEventType::VoteCast,
        );
});

it('binds neutral-flow request failure and rate-limit telemetry to the exact window', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
        'voting.rate_limits.verify_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
    ]);
    $window = taskFiveSecurityWindow();
    $controls = app(NeutralVerificationControls::class);
    $state = $controls->create($window, Hash::make('123456'));

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $controls->resend(
        $window,
        $state->decoyId,
    );
    $controls->resend(
        $window,
        $state->decoyId,
    );
    $controls->submit($window, $state->decoyId, '123456');
    $controls->submit($window, $state->decoyId, '123456');

    expect(SecurityEvent::query()->where('voting_window_id', $window->id)->count())->toBe(4)
        ->and(SecurityEvent::query()->whereNull('voting_window_id')->count())->toBe(0)
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::VerificationRequested)->count())->toBe(1)
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::VerificationFailed)->count())->toBe(1)
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::RateLimited)->count())->toBe(2);
});

function taskFiveSecurityWindow(): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => 'task-five-security-window',
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}
