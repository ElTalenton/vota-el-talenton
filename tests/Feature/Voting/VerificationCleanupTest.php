<?php

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
        'voting.retention.expired_pending_grace_hours' => 24,
        'voting.retention.consumed_tombstone_days' => 7,
        'voting.retention.failed_event_days' => 7,
        'voting.retention.security_event_days' => 30,
        'voting.retention.chunk_size' => 2,
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('minimizes expired pending verified-unused and old consumed capabilities without deleting votes', function () {
    $window = cleanupWindow();
    $expiredPending = cleanupVerification($window, ['expires_at' => now()->subHours(25)]);
    $expiredVerified = cleanupVerification($window, ['expires_at' => now()->subSecond(), 'verified_at' => now()->subMinute()]);
    $oldConsumed = cleanupVerification($window, ['expires_at' => now()->subDays(8), 'verified_at' => now()->subDays(8), 'used_at' => now()->subDays(8)]);
    $pendingInGrace = cleanupVerification($window, ['expires_at' => now()->subHour()]);
    $consumedInGrace = cleanupVerification($window, ['expires_at' => now()->subDay(), 'verified_at' => now()->subDay(), 'used_at' => now()->subDay()]);
    $active = cleanupVerification($window, ['expires_at' => now()->addMinute()]);
    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => cleanupProjectId(),
        'voter_identity_hash' => $oldConsumed->email_hash,
        'verification_id' => $oldConsumed->id,
    ]);

    expect(Artisan::call('voting:prune-verifications'))->toBe(0);

    foreach ([$expiredPending, $expiredVerified, $oldConsumed] as $verification) {
        expect($verification->fresh())
            ->email_encrypted->toBeNull()
            ->flow_token_hash->toBeNull()
            ->code_hash->toBeNull()
            ->ip_hash->toBeNull();
    }

    expect($active->fresh()->email_encrypted)->toBe('cleanup@example.com')
        ->and($pendingInGrace->fresh()->email_encrypted)->toBe('cleanup@example.com')
        ->and($consumedInGrace->fresh()->email_encrypted)->toBe('cleanup@example.com')
        ->and(VoteVerification::query()->count())->toBe(6)
        ->and(Vote::query()->count())->toBe(1)
        ->and(Artisan::call('voting:prune-verifications'))->toBe(0);
});

it('releases an expired verified active flow so the mailbox can start a new verification', function () {
    $window = cleanupWindow();
    $expiredVerified = cleanupVerification($window, [
        'active_slot' => 1,
        'expires_at' => now()->subSecond(),
        'verified_at' => now()->subMinute(),
    ]);

    Artisan::call('voting:prune-verifications');

    expect($expiredVerified->fresh()->active_slot)->toBeNull()
        ->and($expiredVerified->fresh()->email_encrypted)->toBeNull()
        ->and($expiredVerified->fresh()->flow_token_hash)->toBeNull();
});

it('prunes noisy and old events using explicit retention boundaries', function () {
    $failedOld = cleanupEvent(SecurityEventType::VerificationFailed, now()->subDays(8));
    $failedFresh = cleanupEvent(SecurityEventType::VerificationFailed, now()->subDays(6));
    $voteOld = cleanupEvent(SecurityEventType::VoteCast, now()->subDays(31));
    $voteFresh = cleanupEvent(SecurityEventType::VoteCast, now()->subDays(29));

    Artisan::call('voting:prune-verifications');

    expect(SecurityEvent::query()->whereKey($failedOld)->exists())->toBeFalse()
        ->and(SecurityEvent::query()->whereKey($failedFresh)->exists())->toBeTrue()
        ->and(SecurityEvent::query()->whereKey($voteOld)->exists())->toBeFalse()
        ->and(SecurityEvent::query()->whereKey($voteFresh)->exists())->toBeTrue();
});

it('registers the cleanup command on an hourly non-overlapping schedule', function () {
    $events = app(Schedule::class)->events();
    $cleanup = collect($events)->first(fn ($event): bool => str_contains((string) $event->command, 'voting:prune-verifications'));

    expect($cleanup)->not->toBeNull()
        ->and($cleanup?->expression)->toBe('0 * * * *')
        ->and($cleanup?->withoutOverlapping)->toBeTrue();
});

function cleanupWindow(): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => 'cleanup-window',
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function cleanupVerification(VotingWindow $window, array $attributes = []): VoteVerification
{
    return VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => str_repeat('d', 64),
        'email_encrypted' => 'cleanup@example.com',
        'flow_token_hash' => str_repeat('e', 64),
        'code_hash' => str_repeat('f', 64),
        'ip_hash' => str_repeat('1', 64),
        'active_slot' => null,
        'expires_at' => now()->subHours(24),
        'last_sent_at' => now()->subDays(2),
        ...$attributes,
    ]);
}

function cleanupProjectId(): int
{
    return DB::table('projects')->insertGetId([
        'slug' => 'cleanup-project', 'team_name' => 'Team', 'project_name' => 'Project',
        'island' => 'Tenerife', 'summary' => 'Summary', 'description' => 'Description',
        'display_order' => 1, 'media_state' => 'none', 'is_fictitious' => true,
        'is_published' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function cleanupEvent(SecurityEventType $type, CarbonImmutable $createdAt): int
{
    return DB::table('security_events')->insertGetId([
        'event_type' => $type->value,
        'created_at' => $createdAt,
    ]);
}
