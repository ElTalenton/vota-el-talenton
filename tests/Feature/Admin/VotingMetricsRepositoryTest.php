<?php

use App\Enums\SecurityEventType;
use App\Enums\VotingWindowStatus;
use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Admin\VotingMetricsRepository;
use Carbon\CarbonImmutable;
use Database\Seeders\ProjectSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['voting.window.event_key' => 'talenton-2026']);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    $this->seed(ProjectSeeder::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('fails closed when the exact configured voting window is missing without creating one', function () {
    expect(fn () => app(VotingMetricsRepository::class)->snapshot())
        ->toThrow(ModelNotFoundException::class)
        ->and(VotingWindow::query()->count())->toBe(0);
});

it('returns the nine editorial projects and a truthful empty snapshot for the exact window', function () {
    taskFiveMetricsWindow();
    Project::factory()->create([
        'display_order' => 0,
        'project_name' => '[UNPUBLISHED WITHOUT HISTORY]',
        'is_published' => false,
    ]);

    $snapshot = app(VotingMetricsRepository::class)->snapshot(
        CarbonImmutable::parse('2026-08-13 18:00:00 UTC'),
    );

    expect($snapshot->windowStatus)->toBe(VotingWindowStatus::Open)
        ->and($snapshot->totalValidVotes)->toBe(0)
        ->and($snapshot->lastVoteAtUtc)->toBeNull()
        ->and($snapshot->verificationRequests)->toBe(0)
        ->and($snapshot->verificationFailures)->toBe(0)
        ->and($snapshot->rateLimitedEvents)->toBe(0)
        ->and($snapshot->flaggedEvents)->toBeNull()
        ->and($snapshot->projects)->toHaveCount(9)
        ->and(array_map(fn ($row) => $row->displayOrder, $snapshot->projects))->toBe(range(1, 9))
        ->and(array_sum(array_map(fn ($row) => $row->validVotes, $snapshot->projects)))->toBe(0)
        ->and(array_sum(array_map(fn ($row) => $row->percentageTenths, $snapshot->projects)))->toBe(0)
        ->and(json_encode($snapshot, JSON_THROW_ON_ERROR))->not->toContain('UNPUBLISHED WITHOUT HISTORY');
});

it('uses one exact-window rollup and retains a candidature that has historical votes after unpublish', function () {
    $window = taskFiveMetricsWindow();
    $otherWindow = taskFiveMetricsWindow('another-event');
    $projects = Project::query()->orderBy('display_order')->get();
    $historical = $projects->last();

    taskFiveMetricsVote($window, $projects[0], 'identity-a', '2026-08-13 17:40:00 UTC');
    taskFiveMetricsVote($window, $projects[0], 'identity-b', '2026-08-13 17:50:00 UTC');
    taskFiveMetricsVote($window, $projects[1], 'identity-c', '2026-08-13 17:55:00 UTC');
    taskFiveMetricsVote($window, $historical, 'identity-d', '2026-08-13 17:59:00 UTC');
    taskFiveMetricsVote($otherWindow, $projects[2], 'other-window', '2026-08-13 17:59:59 UTC');
    $historical->update(['is_published' => false]);
    Project::factory()->create([
        'display_order' => 99,
        'project_name' => '[UNRELATED UNPUBLISHED]',
        'is_published' => false,
    ]);

    $snapshot = app(VotingMetricsRepository::class)->snapshot();
    $rows = collect($snapshot->projects)->keyBy('projectId');

    expect($snapshot->totalValidVotes)->toBe(4)
        ->and($snapshot->lastVoteAtUtc?->toIso8601String())->toBe('2026-08-13T17:59:00+00:00')
        ->and($rows[$projects[0]->id]->validVotes)->toBe(2)
        ->and($rows[$projects[1]->id]->validVotes)->toBe(1)
        ->and($rows[$historical->id]->validVotes)->toBe(1)
        ->and($rows[$historical->id]->isPublished)->toBeFalse()
        ->and($rows)->toHaveCount(9)
        ->and($rows->contains(fn ($row) => $row->projectName === '[UNRELATED UNPUBLISHED]'))->toBeFalse();
});

it('allocates percentage tenths by deterministic largest remainder with editorial tie breaking', function () {
    $window = taskFiveMetricsWindow();
    $projects = Project::query()->orderBy('display_order')->take(3)->get();

    foreach ($projects as $index => $project) {
        taskFiveMetricsVote($window, $project, 'tie-'.$index, '2026-08-13 17:5'.$index.':00 UTC');
    }

    $snapshot = app(VotingMetricsRepository::class)->snapshot();
    $tenths = array_map(fn ($row) => $row->percentageTenths, $snapshot->projects);

    expect(array_slice($tenths, 0, 3))->toBe([334, 333, 333])
        ->and(array_sum($tenths))->toBe(1000);
});

it('counts only exact-window operational signals from the rolling previous 24 hours', function () {
    $window = taskFiveMetricsWindow();
    $other = taskFiveMetricsWindow('other-operational-window');

    taskFiveMetricsEvent($window, SecurityEventType::VerificationRequested, '2026-08-12 18:00:00 UTC');
    taskFiveMetricsEvent($window, SecurityEventType::VerificationRequested, '2026-08-13 17:00:00 UTC');
    taskFiveMetricsEvent($window, SecurityEventType::VerificationFailed, '2026-08-13 16:00:00 UTC');
    taskFiveMetricsEvent($window, SecurityEventType::RateLimited, '2026-08-13 15:00:00 UTC');
    taskFiveMetricsEvent($window, SecurityEventType::VoteCast, '2026-08-13 14:00:00 UTC');
    taskFiveMetricsEvent($window, SecurityEventType::VerificationFailed, '2026-08-12 17:59:59 UTC');
    taskFiveMetricsEvent($other, SecurityEventType::RateLimited, '2026-08-13 17:30:00 UTC');

    $snapshot = app(VotingMetricsRepository::class)->snapshot();

    expect($snapshot->verificationRequests)->toBe(2)
        ->and($snapshot->verificationFailures)->toBe(1)
        ->and($snapshot->rateLimitedEvents)->toBe(1)
        ->and($snapshot->operationalPeriodStartsAtUtc->toIso8601String())->toBe('2026-08-12T18:00:00+00:00');
});

it('counts real SQLite model timestamps at and within the rolling boundary', function () {
    $window = taskFiveMetricsWindow();
    $within = taskFiveMetricsEvent(
        $window,
        SecurityEventType::VerificationRequested,
        '2026-08-12 19:00:00 UTC',
    );
    taskFiveMetricsEvent(
        $window,
        SecurityEventType::VerificationRequested,
        '2026-08-12 18:00:00 UTC',
    );
    taskFiveMetricsEvent(
        $window,
        SecurityEventType::VerificationRequested,
        '2026-08-12 17:59:59 UTC',
    );

    if (DB::connection()->getDriverName() === 'sqlite') {
        expect($within->getRawOriginal('created_at'))
            ->toBe('2026-08-12 19:00:00.000000+00:00');
    }

    $snapshot = app(VotingMetricsRepository::class)->snapshot(
        CarbonImmutable::parse('2026-08-13 18:00:00 UTC'),
    );

    expect($snapshot->verificationRequests)->toBe(2)
        ->and($snapshot->operationalPeriodStartsAtUtc->toIso8601String())->toBe('2026-08-12T18:00:00+00:00');
});

it('returns aggregate DTOs without voter identity network verification or recoverable email data', function () {
    $window = taskFiveMetricsWindow();
    $project = Project::query()->orderBy('display_order')->firstOrFail();
    taskFiveMetricsVote($window, $project, 'sentinel-identity', '2026-08-13 17:30:00 UTC');
    taskFiveMetricsEvent($window, SecurityEventType::VerificationFailed, '2026-08-13 17:31:00 UTC', [
        'email_hash' => str_repeat('e', 64),
        'ip_hash' => str_repeat('f', 64),
        'verification_public_id' => '01923456-7890-7000-8000-000000000001',
    ]);

    $serialized = json_encode(app(VotingMetricsRepository::class)->snapshot(), JSON_THROW_ON_ERROR);

    expect($serialized)
        ->not->toContain(hash('sha256', 'sentinel-identity'))
        ->not->toContain(str_repeat('e', 64))
        ->not->toContain(str_repeat('f', 64))
        ->not->toContain('01923456-7890-7000-8000-000000000001')
        ->not->toContain('email')
        ->not->toContain('ip_hash');
});

function taskFiveMetricsWindow(string $eventKey = 'talenton-2026'): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $eventKey,
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function taskFiveMetricsVote(
    VotingWindow $window,
    Project $project,
    string $identity,
    string $createdAt,
): Vote {
    $identityHash = hash('sha256', $identity);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $identityHash,
        'expires_at' => CarbonImmutable::parse('2026-08-13 19:00:00 UTC'),
        'verified_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'used_at' => CarbonImmutable::parse($createdAt),
        'last_sent_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'active_slot' => null,
    ]);
    $vote = Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => $identityHash,
        'verification_id' => $verification->id,
    ]);
    $vote->forceFill(['created_at' => CarbonImmutable::parse($createdAt)])->save();

    return $vote->fresh();
}

/** @param array<string, string> $attributes */
function taskFiveMetricsEvent(
    VotingWindow $window,
    SecurityEventType $type,
    string $createdAt,
    array $attributes = [],
): SecurityEvent {
    $event = SecurityEvent::query()->create([
        'voting_window_id' => $window->id,
        'event_type' => $type,
        ...$attributes,
    ]);
    $event->forceFill(['created_at' => CarbonImmutable::parse($createdAt)])->save();

    return $event->fresh();
}
