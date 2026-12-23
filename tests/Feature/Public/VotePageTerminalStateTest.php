<?php

use App\Livewire\VotePage;
use App\Models\Project;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\VerificationCodeSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
        'voting.identity_key' => 'terminal-vote-test-key',
        'voting.rate_limits.request_email.max_attempts' => 50,
        'voting.rate_limits.verify_email.max_attempts' => 50,
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
    session()->forget('voting.public-flow');
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    session()->forget('voting.public-flow');
});

it('restores a successful terminal receipt on a later Livewire mount and rejects query tampering', function () {
    [$recordedProject, $otherProject, $receipt] = terminalVoteFixture('livewire-terminal@example.test');

    $component = Livewire::withQueryParams(['proyecto' => $otherProject->slug])
        ->test(VotePage::class)
        ->assertSet('screen', 'success')
        ->assertSet('selectedProjectSlug', $recordedProject->slug)
        ->assertSet('proyecto', $recordedProject->slug)
        ->assertSee('Tu voto se ha registrado')
        ->assertSee($recordedProject->project_name)
        ->assertDontSee($otherProject->project_name)
        ->assertDontSee('Confirmar voto')
        ->assertDontSee('Cambiar candidatura');

    $component
        ->set('proyecto', $otherProject->slug)
        ->assertSet('screen', 'success')
        ->assertSet('selectedProjectSlug', $recordedProject->slug)
        ->call('changeProject')
        ->assertSet('screen', 'success')
        ->assertSet('selectedProjectSlug', $recordedProject->slug)
        ->set('selectedProjectSlug', $otherProject->slug)
        ->call('confirmVote')
        ->assertSet('screen', 'success')
        ->assertSet('selectedProjectSlug', $recordedProject->slug);

    expect(session()->get('voting.public-flow'))->toMatchArray($receipt)
        ->and(Vote::query()->count())->toBe(1)
        ->and(Vote::query()->sole()->project_id)->toBe($recordedProject->id);
});

it('renders the authoritative terminal vote on a direct same-session HTTP request', function () {
    [$recordedProject, $otherProject, $receipt] = terminalVoteFixture('http-terminal@example.test');

    $this->withSession(['voting.public-flow' => $receipt])
        ->get(route('vote', ['proyecto' => $otherProject->slug]))
        ->assertOk()
        ->assertSeeText('Tu voto se ha registrado')
        ->assertSeeText($recordedProject->project_name)
        ->assertDontSeeText($otherProject->project_name)
        ->assertDontSeeText('Confirmar voto')
        ->assertDontSeeText('Cambiar candidatura');

    expect(Vote::query()->count())->toBe(1)
        ->and(Vote::query()->sole()->project_id)->toBe($recordedProject->id);
});

it('keeps the recorded candidature authoritative if it is unpublished after the vote', function () {
    [$recordedProject, $otherProject] = terminalVoteFixture('unpublished-terminal@example.test');
    $recordedProject->update(['is_published' => false]);

    Livewire::withQueryParams(['proyecto' => $otherProject->slug])
        ->test(VotePage::class)
        ->assertSet('screen', 'success')
        ->assertSet('selectedProjectSlug', $recordedProject->slug)
        ->assertSet('proyecto', $recordedProject->slug)
        ->assertSee($recordedProject->project_name)
        ->assertDontSee($otherProject->project_name)
        ->assertDontSee('Confirmar voto')
        ->assertDontSee('Cambiar candidatura');

    expect(Vote::query()->sole()->project_id)->toBe($recordedProject->id);
});

it('keeps a mailbox-proven already-voted outcome terminal without retaining voter identity', function () {
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    $selectedProject = Project::factory()->create([
        'slug' => 'terminal-already-selected',
        'project_name' => '[PROYECTO YA VOTÓ SELECCIONADO]',
        'display_order' => 1,
    ]);
    $otherProject = Project::factory()->create([
        'slug' => 'terminal-already-tampered',
        'project_name' => '[PROYECTO YA VOTÓ MANIPULADO]',
        'display_order' => 2,
    ]);
    $component = Livewire::withQueryParams(['proyecto' => $selectedProject->slug])
        ->test(VotePage::class)
        ->set('email', 'terminal-already@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    Vote::query()->create([
        'voting_window_id' => $verification->voting_window_id,
        'project_id' => $selectedProject->id,
        'voter_identity_hash' => $verification->email_hash,
        'verification_id' => $verification->id,
    ]);
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    $component
        ->set('code', $code)
        ->call('submitCode')
        ->assertSet('screen', 'already-voted');

    $receipt = session()->get('voting.public-flow');

    expect($receipt)->toBeArray()
        ->and($receipt)->not->toHaveKeys(['public_id', 'flow_token', 'email_hash', 'terminal_project_slug']);

    Livewire::withQueryParams(['proyecto' => $otherProject->slug])
        ->test(VotePage::class)
        ->assertSet('screen', 'already-voted')
        ->assertSet('selectedProjectSlug', null)
        ->assertSee('Este correo ya ha votado')
        ->assertDontSee($selectedProject->project_name)
        ->assertDontSee($otherProject->project_name)
        ->assertDontSee('Confirmar voto')
        ->assertDontSee('Cambiar candidatura');

    expect(Vote::query()->count())->toBe(1);
});

/** @return array{Project, Project, array<string, mixed>} */
function terminalVoteFixture(string $email): array
{
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    $recordedProject = Project::factory()->create([
        'slug' => 'terminal-recorded-project',
        'project_name' => '[PROYECTO TERMINAL REGISTRADO]',
        'display_order' => 1,
    ]);
    $otherProject = Project::factory()->create([
        'slug' => 'terminal-tampered-project',
        'project_name' => '[PROYECTO TERMINAL MANIPULADO]',
        'display_order' => 2,
    ]);
    $component = Livewire::withQueryParams(['proyecto' => $recordedProject->slug])
        ->test(VotePage::class)
        ->set('email', $email)
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();
    $code = app(LocalVerificationCodeSender::class)->peek($verification->public_id);

    $component
        ->set('code', $code)
        ->call('submitCode')
        ->assertSet('screen', 'review')
        ->call('confirmVote')
        ->assertSet('screen', 'success');

    $receipt = session()->get('voting.public-flow');

    expect($receipt)->toBeArray()
        ->and($receipt['terminal'] ?? false)->toBeTrue()
        ->and(Vote::query()->sole()->project_id)->toBe($recordedProject->id);

    return [$recordedProject, $otherProject, $receipt];
}
