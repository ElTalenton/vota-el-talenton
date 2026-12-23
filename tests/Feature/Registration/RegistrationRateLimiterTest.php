<?php

use App\Registration\Identity\RegistrationIdentityHasher;
use App\Registration\RateLimit\RegistrationRateLimiter;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('l', 32)),
        'registration.identity_key' => 'registration-rate-limiter-test-key',
        'registration.rate_limits.submit_email' => ['max_attempts' => 2, 'decay_minutes' => 15],
        'registration.rate_limits.submit_ip' => ['max_attempts' => 5, 'decay_minutes' => 15],
    ]);
    Cache::flush();
});

it('allows submissions until the email limit is reached', function () {
    $limiter = app(RegistrationRateLimiter::class);

    $first = $limiter->consume('one@example.com', '192.0.2.50');
    $second = $limiter->consume('one@example.com', '192.0.2.50');
    $third = $limiter->consume('one@example.com', '192.0.2.50');

    expect($first->allowed)->toBeTrue()
        ->and($second->allowed)->toBeTrue()
        ->and($third->allowed)->toBeFalse()
        ->and($third->retryAfterSeconds)->not->toBeNull();
});

it('refuses to consume while a concurrent request already holds the rate-limit lock', function () {
    $limiter = app(RegistrationRateLimiter::class);
    $emailKey = 'registration:submit:email:'.app(RegistrationIdentityHasher::class)->hash('locked@example.com');
    $lockKey = 'registration:rate-lock:'.hash('sha256', $emailKey);
    $externalLock = Cache::lock($lockKey, 5);

    expect($externalLock->get())->toBeTrue();

    try {
        $decision = $limiter->consume('locked@example.com', '192.0.2.51');

        expect($decision->allowed)->toBeFalse();
    } finally {
        $externalLock->release();
    }
});
