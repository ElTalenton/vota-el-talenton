<?php

use App\Enums\PopularVoteResultStatus;
use App\Enums\SecurityEventType;
use App\Livewire\Admin\VotingWindowForm;
use App\Models\Project;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\VotingWindow;
use App\Voting\Admin\CanaryLocalDateTime;
use App\Voting\Admin\UpdateVotingWindow;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    config(['voting.window.event_key' => 'talenton-2026']);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('strictly resolves ordinary Canary summer and winter wall times to UTC', function (
    string $local,
    string $expectedUtc,
) {
    expect(app(CanaryLocalDateTime::class)->resolve($local)->toIso8601String())->toBe($expectedUtc);
})->with([
    'summer' => ['2026-08-13T19:00', '2026-08-13T18:00:00+00:00'],
    'winter' => ['2026-12-13T19:00', '2026-12-13T19:00:00+00:00'],
]);

it('rejects malformed nonexistent and ambiguous Canary wall times instead of coercing them', function (
    string $local,
    string $message,
) {
    expect(fn () => app(CanaryLocalDateTime::class)->resolve($local))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'malformed' => ['13/08/2026 19:00', 'formato'],
    'calendar-invalid' => ['2026-02-30T12:00', 'formato'],
    'spring gap' => ['2026-03-29T01:30', 'no existe'],
    'autumn fold' => ['2026-10-25T01:30', 'ambigua'],
]);

it('updates the exact window in UTC and records one fixed-schema audit event atomically', function () {
    $window = taskFiveAdminWindow();
    $admin = User::factory()->create(['is_admin' => true]);

    $updated = app(UpdateVotingWindow::class)->execute(
        $admin,
        '2026-08-13T19:00',
        '2026-08-13T21:30',
    );
    $event = SecurityEvent::query()->sole();

    expect($updated->is($window))->toBeTrue()
        ->and($updated->opens_at?->toIso8601String())->toBe('2026-08-13T18:00:00+00:00')
        ->and($updated->closes_at?->toIso8601String())->toBe('2026-08-13T20:30:00+00:00')
        ->and($updated->timezone)->toBe('Atlantic/Canary')
        ->and($event->event_type)->toBe(SecurityEventType::VotingWindowUpdated)
        ->and($event->voting_window_id)->toBe($window->id)
        ->and($event->actor_user_id)->toBe($admin->id)
        ->and($event->verification_public_id)->toBeNull()
        ->and($event->email_hash)->toBeNull()
        ->and($event->ip_hash)->toBeNull()
        ->and($event->metadata)->toBe([
            'opens_at_utc' => '2026-08-13T18:00:00+00:00',
            'closes_at_utc' => '2026-08-13T20:30:00+00:00',
        ]);
});

it('accepts blank blank and opening-only configurations without inventing dates', function () {
    $window = taskFiveAdminWindow([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 20:00:00 UTC',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $blank = app(UpdateVotingWindow::class)->execute($admin, null, null);
    expect($blank->opens_at)->toBeNull()->and($blank->closes_at)->toBeNull();

    $openingOnly = app(UpdateVotingWindow::class)->execute($admin, '2026-12-13T19:00', null);
    expect($openingOnly->opens_at?->toIso8601String())->toBe('2026-12-13T19:00:00+00:00')
        ->and($openingOnly->closes_at)->toBeNull();
});

it('rejects impossible voting intervals without changing the stored window', function (
    ?string $opensAt,
    ?string $closesAt,
) {
    $window = taskFiveAdminWindow([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 20:00:00 UTC',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    expect(fn () => app(UpdateVotingWindow::class)->execute($admin, $opensAt, $closesAt))
        ->toThrow(ValidationException::class)
        ->and($window->fresh()->opens_at?->toIso8601String())->toBe('2026-08-13T17:00:00+00:00')
        ->and(SecurityEvent::query()->count())->toBe(0);
})->with([
    'close without open' => [null, '2026-08-13T21:00'],
    'equal instants' => ['2026-08-13T19:00', '2026-08-13T19:00'],
    'close before open' => ['2026-08-13T20:00', '2026-08-13T19:00'],
    'spring gap open' => ['2026-03-29T01:30', null],
    'autumn fold close' => ['2026-10-25T00:30', '2026-10-25T01:30'],
]);

it('refuses to reopen a closed window once a popular-result snapshot exists', function () {
    $window = taskFiveAdminWindow([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 17:30:00 UTC',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);
    $winner = Project::factory()->create(['is_published' => true]);
    DB::table('popular_vote_results')->insert([
        'voting_window_id' => $window->id,
        'status' => PopularVoteResultStatus::Decided->value,
        'winner_project_id' => $winner->id,
        'total_valid_votes' => 1,
        'window_closed_at' => $window->closes_at,
        'computed_at' => now(),
        'computed_by_user_id' => $admin->id,
        'is_published' => false,
        'published_at' => null,
        'published_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => app(UpdateVotingWindow::class)->execute(
        $admin,
        '2026-08-13T18:00',
        '2026-08-13T21:00',
    ))->toThrow(ValidationException::class)
        ->and($window->fresh()->closes_at?->toIso8601String())->toBe('2026-08-13T17:30:00+00:00')
        ->and(SecurityEvent::query()->count())->toBe(0);
});

it('preserves the prior update behavior before the popular-results migration is available', function () {
    $window = taskFiveAdminWindow([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 17:30:00 UTC',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);
    Schema::drop('popular_vote_results');

    $updated = app(UpdateVotingWindow::class)->execute(
        $admin,
        '2026-08-13T19:30',
        '2026-08-13T20:30',
    );

    expect($updated->opens_at?->toIso8601String())->toBe('2026-08-13T18:30:00+00:00')
        ->and($updated->closes_at?->toIso8601String())->toBe('2026-08-13T19:30:00+00:00')
        ->and(SecurityEvent::query()->count())->toBe(1);
});

it('fails closed when the exact configured window is missing and never creates one', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    expect(fn () => app(UpdateVotingWindow::class)->execute($admin, null, null))
        ->toThrow(ModelNotFoundException::class)
        ->and(VotingWindow::query()->count())->toBe(0)
        ->and(SecurityEvent::query()->count())->toBe(0);
});

it('rolls back the window update when the required audit insert fails', function () {
    $window = taskFiveAdminWindow([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 20:00:00 UTC',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);
    DB::unprepared(<<<'SQL'
        CREATE TRIGGER task_five_fail_window_audit
        BEFORE INSERT ON security_events
        WHEN NEW.event_type = 'voting_window_updated'
        BEGIN
            SELECT RAISE(ABORT, 'task five forced audit failure');
        END
        SQL);

    expect(fn () => app(UpdateVotingWindow::class)->execute(
        $admin,
        '2026-08-13T19:00',
        '2026-08-13T21:30',
    ))->toThrow(QueryException::class)
        ->and($window->fresh()->opens_at?->toIso8601String())->toBe('2026-08-13T17:00:00+00:00')
        ->and($window->fresh()->closes_at?->toIso8601String())->toBe('2026-08-13T20:00:00+00:00')
        ->and(SecurityEvent::query()->count())->toBe(0);
});

it('authorizes the action and every public Livewire operation independent of route middleware', function () {
    taskFiveAdminWindow();
    $nonAdmin = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);

    expect(fn () => app(UpdateVotingWindow::class)->execute($nonAdmin, null, null))
        ->toThrow(AuthorizationException::class);

    Livewire::actingAs($nonAdmin);
    Livewire::test(VotingWindowForm::class)->assertForbidden();

    Livewire::actingAs($admin);
    $component = Livewire::test(VotingWindowForm::class);
    Livewire::actingAs($nonAdmin);
    $component->call('save')->assertForbidden();
});

it('lets an admin save local Canary inputs and keeps timezone server controlled', function () {
    taskFiveAdminWindow();
    $admin = User::factory()->create(['is_admin' => true]);

    Livewire::actingAs($admin);
    Livewire::test(VotingWindowForm::class)
        ->assertSet('opensAtLocal', null)
        ->assertSet('closesAtLocal', null)
        ->set('opensAtLocal', '2026-12-13T19:00')
        ->set('closesAtLocal', '2026-12-13T20:00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Ventana actualizada');

    $window = VotingWindow::query()->sole();
    expect($window->opens_at?->toIso8601String())->toBe('2026-12-13T19:00:00+00:00')
        ->and($window->closes_at?->toIso8601String())->toBe('2026-12-13T20:00:00+00:00')
        ->and($window->timezone)->toBe('Atlantic/Canary');
});

it('marks and focuses the closing field when the submitted interval is invalid', function () {
    $window = taskFiveAdminWindow([
        'opens_at' => '2026-08-13 17:00:00 UTC',
        'closes_at' => '2026-08-13 20:00:00 UTC',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    Livewire::actingAs($admin);
    $component = Livewire::test(VotingWindowForm::class)
        ->set('opensAtLocal', '2026-08-13T20:00')
        ->set('closesAtLocal', '2026-08-13T19:00')
        ->call('save')
        ->assertHasErrors(['closesAtLocal' => 'El cierre debe ser posterior a la apertura.'])
        ->assertDispatched('voting-window-validation-failed', target: 'closes-at-local');
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$component->html(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $form = $xpath->query('//form')->item(0);
    $opensAt = $xpath->query('//*[@id="opens-at-local"]')->item(0);
    $closesAt = $xpath->query('//*[@id="closes-at-local"]')->item(0);

    expect($form)->toBeInstanceOf(DOMElement::class)
        ->and($form->getAttribute('x-on:voting-window-validation-failed.window'))->toContain('$event.detail.target')
        ->and($form->getAttribute('x-on:voting-window-validation-failed.window'))->toContain('.focus()')
        ->and($opensAt)->toBeInstanceOf(DOMElement::class)
        ->and($opensAt->getAttribute('aria-invalid'))->toBe('false')
        ->and($closesAt)->toBeInstanceOf(DOMElement::class)
        ->and($closesAt->getAttribute('aria-invalid'))->toBe('true')
        ->and($closesAt->getAttribute('aria-describedby'))->toContain('closes-at-error')
        ->and($xpath->query('//*[@id="closes-at-error" and @role="alert"]')->length)->toBe(1)
        ->and($xpath->query('//*[@role="status"]//*[normalize-space()="El cierre debe ser posterior a la apertura."]')->length)->toBe(0)
        ->and($window->fresh()->opens_at?->toIso8601String())->toBe('2026-08-13T17:00:00+00:00')
        ->and($window->fresh()->closes_at?->toIso8601String())->toBe('2026-08-13T20:00:00+00:00');
});

/** @param array<string, string|null> $attributes */
function taskFiveAdminWindow(array $attributes = []): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => 'talenton-2026',
        'opens_at' => null,
        'closes_at' => null,
        'timezone' => 'Atlantic/Canary',
        ...$attributes,
    ]);
}
