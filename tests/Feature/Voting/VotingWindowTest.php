<?php

use App\Enums\VotingWindowStatus;
use App\Models\VotingWindow;
use App\Voting\Window\VotingWindowService;
use Carbon\CarbonImmutable;

it('treats a window without an opening date as upcoming', function () {
    $window = createWindowForStatus();

    expect((new VotingWindowService)->status(
        $window,
        CarbonImmutable::parse('2026-08-13 12:00:00', 'UTC'),
    ))->toBe(VotingWindowStatus::Upcoming);
});

it('derives upcoming open and closed states at exact boundaries', function (
    string $instant,
    string $expected,
) {
    $window = VotingWindow::query()->create([
        'event_key' => 'boundary-'.str_replace([' ', ':'], '-', $instant),
        'opens_at' => CarbonImmutable::parse('2026-08-13 18:00:00', 'UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00', 'UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);

    expect((new VotingWindowService)->status(
        $window,
        CarbonImmutable::parse($instant, 'UTC'),
    ))->toBe(VotingWindowStatus::from($expected));
})->with([
    'before opening' => ['2026-08-13 17:59:59', 'upcoming'],
    'opening instant' => ['2026-08-13 18:00:00', 'open'],
    'before closing' => ['2026-08-13 19:59:59', 'open'],
    'closing instant' => ['2026-08-13 20:00:00', 'closed'],
    'after closing' => ['2026-08-13 20:00:01', 'closed'],
]);

it('keeps an opened window without a closing date open', function () {
    $window = VotingWindow::query()->create([
        'event_key' => 'open-without-close',
        'opens_at' => CarbonImmutable::parse('2026-08-13 18:00:00', 'UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);

    expect((new VotingWindowService)->status(
        $window,
        CarbonImmutable::parse('2030-01-01 00:00:00', 'UTC'),
    ))->toBe(VotingWindowStatus::Open);
});

it('compares UTC persistence with the Canarias daylight-saving instant', function () {
    $window = VotingWindow::query()->create([
        'event_key' => 'canarias-dst',
        'opens_at' => CarbonImmutable::parse('2026-08-13 18:00:00', 'UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00', 'UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
    $service = new VotingWindowService;

    expect($service->status(
        $window,
        CarbonImmutable::parse('2026-08-13 18:59:59', 'Atlantic/Canary'),
    ))->toBe(VotingWindowStatus::Upcoming)
        ->and($service->status(
            $window,
            CarbonImmutable::parse('2026-08-13 19:00:00', 'Atlantic/Canary'),
        ))->toBe(VotingWindowStatus::Open)
        ->and($window->fresh()->opens_at?->timezoneName)->toBe('UTC')
        ->and($window->fresh()->opens_at?->format('Y-m-d H:i:s'))->toBe('2026-08-13 18:00:00');
});

function createWindowForStatus(): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => 'status-'.strtolower(str()->random(8)),
        'timezone' => 'Atlantic/Canary',
    ]);
}

it('fails closed with a temporary error when the explicit window cannot be loaded', function () {
    expect((new VotingWindowService)->status(
        null,
        CarbonImmutable::parse('2026-08-13 19:00:00', 'Atlantic/Canary'),
    ))->toBe(VotingWindowStatus::TemporaryError);
});
