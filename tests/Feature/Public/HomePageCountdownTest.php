<?php

use App\Models\VotingWindow;
use Carbon\CarbonImmutable;

afterEach(fn () => CarbonImmutable::setTestNow());

it('renders a live countdown toward a future opens_at while the window is upcoming', function () {
    CarbonImmutable::setTestNow('2026-08-19 12:00:00 UTC');
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        // 2 days, 3 hours, 4 minutes, 5 seconds from "now" above.
        'opens_at' => CarbonImmutable::parse('2026-08-21 15:04:05 UTC'),
        'closes_at' => null,
        'timezone' => 'Atlantic/Canary',
    ]);

    $response = $this->get('/')->assertOk();

    $response
        ->assertSee('data-countdown', false)
        ->assertSee('data-countdown-opens-at="2026-08-21T15:04:05+00:00"', false)
        ->assertSeeInOrder([
            'La votación abre en',
        ]);

    $content = $response->getContent();

    expect($content)->toContain('data-countdown-days class="tabular-nums">2</dd>')
        ->and($content)->toContain('data-countdown-hours class="tabular-nums">03</dd>')
        ->and($content)->toContain('data-countdown-minutes class="tabular-nums">04</dd>')
        ->and($content)->toContain('data-countdown-seconds class="tabular-nums">05</dd>');
});

it('does not render a countdown when no opens_at has been configured yet', function () {
    CarbonImmutable::setTestNow('2026-08-19 12:00:00 UTC');
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => null,
        'closes_at' => null,
        'timezone' => 'Atlantic/Canary',
    ]);

    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-countdown', false)
        ->assertDontSee('La votación abre en');
});

it('does not render the upcoming countdown once the window is open', function () {
    CarbonImmutable::setTestNow('2026-08-19 12:00:00 UTC');
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => CarbonImmutable::parse('2026-08-18 00:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-09-01 00:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);

    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-countdown', false)
        ->assertSee('Ya puedes votar');
});

it('does not render the upcoming countdown once the window has closed', function () {
    CarbonImmutable::setTestNow('2026-09-02 12:00:00 UTC');
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => CarbonImmutable::parse('2026-08-18 00:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-09-01 00:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);

    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-countdown', false)
        ->assertSee('El plazo ha terminado');
});

it('keeps the server authoritative: an opens_at in the past still counts as open, never stuck mid-countdown', function () {
    CarbonImmutable::setTestNow('2026-08-31 00:00:01 UTC');
    VotingWindow::query()->create([
        'event_key' => (string) config('voting.window.event_key'),
        'opens_at' => CarbonImmutable::parse('2026-08-31 00:00:00 UTC'),
        'closes_at' => null,
        'timezone' => 'Atlantic/Canary',
    ]);

    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-countdown', false)
        ->assertSee('Ya puedes votar');
});
