<?php

use App\Voting\Identity\NetworkSignalHasher;
use App\Voting\RateLimit\VotingRateLimiter;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('l', 32)),
        'voting.identity_key' => 'voting-rate-limiter-test-key',
        'voting.rate_limits.request_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
    ]);
    Cache::flush();
});

it('limits repeated verification requests by email signal', function () {
    $signal = str_repeat('a', 64);
    $limiter = app(VotingRateLimiter::class);

    $allowed = $limiter->consume('request', $signal);
    $limited = $limiter->consume('request', $signal);
    $repeated = $limiter->consume('request', $signal);

    expect($allowed->allowed)->toBeTrue()
        ->and($limited->allowed)->toBeFalse()
        ->and($limited->limitedSignal)->toBe('email')
        ->and($limited->shouldRecordEvent)->toBeTrue()
        ->and($repeated->shouldRecordEvent)->toBeFalse();
});

it('namespaces email limits by voting window', function () {
    $limiter = app(VotingRateLimiter::class);
    $signal = str_repeat('b', 64);

    expect($limiter->consume('request', $signal, 2026002)->allowed)->toBeTrue()
        ->and($limiter->consume('request', $signal, 2026002)->allowed)->toBeFalse()
        ->and($limiter->consume('request', $signal, 2026001)->allowed)->toBeTrue();
});

it('does not expose an IP-scoped voting rate-limit primitive', function () {
    expect((new ReflectionClass(NetworkSignalHasher::class))->hasMethod('forIpPurpose'))->toBeFalse();
});

it('seeds and refunds only an email-side request counter', function () {
    config(['voting.rate_limits.request_email' => ['max_attempts' => 3, 'decay_minutes' => 15]]);
    $limiter = app(VotingRateLimiter::class);
    $cacheLimiter = app(CacheRateLimiter::class);
    $hasher = app(NetworkSignalHasher::class);
    $signal = str_repeat('c', 64);
    $key = 'voting:request:email:'.$hasher->forEmailPurpose('request', $signal);

    expect($limiter->seedEmailSignal('request', $signal)->allowed)->toBeTrue()
        ->and($limiter->consume('request', $signal)->allowed)->toBeTrue()
        ->and($limiter->refundEmailSignal('request', $signal))->toBeTrue()
        ->and($cacheLimiter->attempts($key))->toBe(1);
});
