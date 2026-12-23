<?php

use App\Enums\SecurityEventType;
use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
});

it('stores a pending email encrypted and excludes voting secrets from serialization', function () {
    $verification = createVoteVerification(createVotingWindow(), [
        'email_encrypted' => 'Voter.Name+alias@example.com',
    ]);

    $storedEmail = DB::table('vote_verifications')
        ->where('id', $verification->id)
        ->value('email_encrypted');

    expect($storedEmail)
        ->toBeString()
        ->not->toContain('Voter.Name+alias@example.com')
        ->and($verification->fresh()->email_encrypted)
        ->toBe('Voter.Name+alias@example.com')
        ->and($verification->toArray())
        ->not->toHaveKeys([
            'email_hash',
            'email_encrypted',
            'flow_token_hash',
            'code_hash',
            'ip_hash',
        ]);
});

it('casts voting records and exposes their domain relations', function () {
    $window = VotingWindow::query()->create([
        'event_key' => 'schema-casts',
        'opens_at' => Carbon::parse('2026-08-13 18:00:00', 'UTC'),
        'closes_at' => Carbon::parse('2026-08-14 18:00:00', 'UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    $project = createVotingProject();
    $verification = createVoteVerification($window, [
        'verified_at' => Carbon::parse('2026-08-13 18:05:00', 'UTC'),
    ]);
    $vote = Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('a', 64),
        'verification_id' => $verification->id,
    ]);
    $event = SecurityEvent::query()->create([
        'event_type' => SecurityEventType::VoteCast,
        'verification_public_id' => $verification->public_id,
        'email_hash' => str_repeat('b', 64),
        'ip_hash' => str_repeat('c', 64),
        'metadata' => ['project_id' => $project->id],
    ]);

    expect($window->fresh()->opens_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($window->fresh()->votes->sole()->is($vote))->toBeTrue()
        ->and($vote->fresh()->votingWindow->is($window))->toBeTrue()
        ->and($vote->fresh()->project->is($project))->toBeTrue()
        ->and($vote->fresh()->verification->is($verification))->toBeTrue()
        ->and($verification->fresh()->vote?->is($vote))->toBeTrue()
        ->and($verification->fresh()->attempt_count)->toBeInt()->toBe(0)
        ->and($vote->fresh()->created_at?->timezoneName)->toBe('UTC')
        ->and($event->fresh()->event_type)->toBe(SecurityEventType::VoteCast)
        ->and($event->fresh()->metadata)->toBe(['project_id' => $project->id])
        ->and($event->fresh()->created_at?->timezoneName)->toBe('UTC');
});

it('enforces one voter identity per voting window at the database boundary', function () {
    $window = createVotingWindow();
    $project = createVotingProject();
    $firstVerification = createVoteVerification($window, ['active_slot' => null]);
    $secondVerification = createVoteVerification($window, ['active_slot' => null]);

    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('d', 64),
        'verification_id' => $firstVerification->id,
    ]);

    expect(fn () => Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('d', 64),
        'verification_id' => $secondVerification->id,
    ]))->toThrow(QueryException::class);
});

it('enforces one vote per verification at the database boundary', function () {
    $window = createVotingWindow();
    $project = createVotingProject();
    $verification = createVoteVerification($window);

    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('e', 64),
        'verification_id' => $verification->id,
    ]);

    expect(fn () => Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('f', 64),
        'verification_id' => $verification->id,
    ]))->toThrow(QueryException::class);
});

it('rejects a vote when its verification belongs to a different voting window', function () {
    $verificationWindow = createVotingWindow('verification-window');
    $voteWindow = createVotingWindow('vote-window');
    $project = createVotingProject();
    $verification = createVoteVerification($verificationWindow);

    expect(fn () => Vote::query()->create([
        'voting_window_id' => $voteWindow->id,
        'project_id' => $project->id,
        'voter_identity_hash' => str_repeat('9', 64),
        'verification_id' => $verification->id,
    ]))->toThrow(QueryException::class);
});

it('allows the same voter identity in a different explicit voting window', function () {
    $firstWindow = createVotingWindow('first-event');
    $secondWindow = createVotingWindow('second-event');
    $project = createVotingProject();

    foreach ([$firstWindow, $secondWindow] as $window) {
        Vote::query()->create([
            'voting_window_id' => $window->id,
            'project_id' => $project->id,
            'voter_identity_hash' => str_repeat('1', 64),
            'verification_id' => createVoteVerification($window)->id,
        ]);
    }

    expect(Vote::query()->count())->toBe(2);
});

it('binds every verification to one explicit voting window', function () {
    $window = createVotingWindow();
    $verification = createVoteVerification($window);

    expect($verification->fresh()->votingWindow->is($window))->toBeTrue()
        ->and($window->fresh()->verifications->sole()->is($verification))->toBeTrue()
        ->and(fn () => DB::table('vote_verifications')->insert([
            'public_id' => (string) Str::uuid(),
            'email_hash' => str_repeat('2', 64),
            'expires_at' => Carbon::parse('2026-08-13 18:10:00', 'UTC'),
            'last_sent_at' => Carbon::parse('2026-08-13 18:00:00', 'UTC'),
            'created_at' => now(),
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
});

it('enforces one unique event key', function () {
    createVotingWindow('talenton-2026');

    expect(fn () => createVotingWindow('talenton-2026'))
        ->toThrow(QueryException::class);
});

it('restricts deleting a window referenced by a verification', function () {
    $window = createVotingWindow('talenton-2026');
    createVoteVerification($window);

    expect(fn () => $window->delete())
        ->toThrow(QueryException::class);
});

it('refuses to change the event key after a voting window is created', function () {
    $window = createVotingWindow('talenton-2026');

    expect(fn () => $window->update(['event_key' => 'another-event']))
        ->toThrow(LogicException::class, 'event key is immutable')
        ->and($window->fresh()->event_key)->toBe('talenton-2026');
});

it('allows expired verification secrets and temporary data to be minimized', function () {
    $window = createVotingWindow();
    $verification = createVoteVerification($window);

    $verification->update([
        'email_encrypted' => null,
        'flow_token_hash' => null,
        'code_hash' => null,
        'ip_hash' => null,
    ]);

    expect($verification->fresh())
        ->email_encrypted->toBeNull()
        ->flow_token_hash->toBeNull()
        ->code_hash->toBeNull()
        ->ip_hash->toBeNull();
});

it('starts every verification at the first code generation', function () {
    $verification = createVoteVerification(createVotingWindow());

    expect($verification->fresh()->code_generation)
        ->toBeInt()
        ->toBe(1);
});

it('rejects security event types outside the application allowlist', function () {
    expect(fn () => SecurityEvent::query()->create([
        'event_type' => 'arbitrary_event',
    ]))->toThrow(ValueError::class);
});

it('hydrates verification timestamps as UTC instants', function () {
    $window = createVotingWindow();
    $verification = createVoteVerification($window, [
        'expires_at' => Carbon::parse('2026-08-13 19:10:00', 'Atlantic/Canary'),
        'last_sent_at' => Carbon::parse('2026-08-13 19:00:00', 'Atlantic/Canary'),
    ]);

    expect($verification->fresh()->expires_at->timezoneName)->toBe('UTC')
        ->and($verification->fresh()->expires_at->format('Y-m-d H:i:s'))->toBe('2026-08-13 18:10:00')
        ->and($verification->fresh()->last_sent_at->timezoneName)->toBe('UTC');
});

it('seeds one explicit voting window without inventing production dates or admins', function () {
    $this->seed();

    $window = VotingWindow::query()->sole();

    expect($window->opens_at)->toBeNull()
        ->and($window->closes_at)->toBeNull()
        ->and($window->event_key)->toBe('talenton-2026')
        ->and($window->timezone)->toBe('Atlantic/Canary')
        ->and(DB::table('users')->count())->toBe(0);
});

function createVoteVerification(VotingWindow $window, array $attributes = []): VoteVerification
{
    return VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => str_repeat('2', 64),
        'email_encrypted' => 'voter@example.com',
        'flow_token_hash' => str_repeat('3', 64),
        'code_hash' => '$2y$04$test-code-hash-placeholder',
        'ip_hash' => str_repeat('4', 64),
        'expires_at' => Carbon::parse('2026-08-13 18:10:00', 'UTC'),
        'last_sent_at' => Carbon::parse('2026-08-13 18:00:00', 'UTC'),
        ...$attributes,
    ]);
}

function createVotingWindow(?string $eventKey = null): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $eventKey ?? 'schema-event-'.Str::lower(Str::random(8)),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function createVotingProject(): Project
{
    return Project::query()->create([
        'slug' => 'schema-project-'.Str::lower(Str::random(8)),
        'team_name' => 'Schema Team',
        'project_name' => 'Schema Project',
        'island' => 'Tenerife',
        'summary' => 'Synthetic schema test project.',
        'description' => 'Synthetic schema test project used only in memory.',
        'display_order' => Project::query()->count() + 1,
        'media_state' => 'none',
        'is_fictitious' => true,
        'is_published' => true,
    ]);
}
