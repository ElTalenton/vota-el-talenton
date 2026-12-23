<?php

use App\Models\Project;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function taskFourOpenWindow(string $eventKey = 'task-four-window'): VotingWindow
{
    return taskFourWindow('2026-08-13 17:00:00 UTC', '2026-08-13 20:00:00 UTC', $eventKey);
}

function taskFourWindow(string $opensAt, ?string $closesAt, string $eventKey = 'task-four-window'): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $eventKey,
        'opens_at' => CarbonImmutable::parse($opensAt),
        'closes_at' => $closesAt === null ? null : CarbonImmutable::parse($closesAt),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function taskFourProject(array $attributes = []): Project
{
    return Project::factory()->create([
        'slug' => 'task-four-project',
        'project_name' => '[PROYECTO FICTICIO TASK FOUR]',
        'team_name' => '[EQUIPO FICTICIO TASK FOUR]',
        'island' => '[ISLA FICTICIA TASK FOUR]',
        'display_order' => 1,
        'is_published' => true,
        ...$attributes,
    ]);
}

/**
 * @return array{VoteVerification, string}
 */
function taskFourVerification(VotingWindow $window, array $attributes = []): array
{
    $flowToken = 'task-four-flow-'.Str::random(48);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => str_repeat('a', 64),
        'email_encrypted' => 'verified@example.test',
        'flow_token_hash' => hash('sha256', $flowToken),
        'code_hash' => 'synthetic-code-hash',
        'ip_hash' => str_repeat('b', 64),
        'expires_at' => CarbonImmutable::parse('2026-08-13 18:10:00 UTC'),
        'verified_at' => CarbonImmutable::parse('2026-08-13 17:59:00 UTC'),
        'last_sent_at' => CarbonImmutable::parse('2026-08-13 17:58:00 UTC'),
        'active_slot' => 1,
        ...$attributes,
    ]);

    return [$verification, $flowToken];
}

function votePageOpenWindow(): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}
