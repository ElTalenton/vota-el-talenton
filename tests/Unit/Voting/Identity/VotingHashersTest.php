<?php

use App\Voting\Identity\NetworkSignalHasher;
use App\Voting\Identity\VoterIdentityHasher;
use Tests\TestCase;

uses(TestCase::class);

it('creates a deterministic voter identity hmac', function () {
    $hasher = new VoterIdentityHasher(key: 'test-voting-key');

    expect($hasher->hash('voter@example.com'))
        ->toBe('45ffc5ce1c83c37cfd8b6f37a8d12c3784d6a05c3aa331673c7e32aa34641e49')
        ->and($hasher->hash('voter@example.com'))
        ->toBe($hasher->hash('voter@example.com'));
});

it('separates voter identity and email rate-limit purposes', function () {
    $identityHasher = new VoterIdentityHasher(key: 'test-voting-key');
    $networkHasher = new NetworkSignalHasher(key: 'test-voting-key');

    expect($networkHasher->forEmail('voter@example.com'))
        ->toBe('4ed3cb12d678603c8c466ffd03ffd6573986c290c2a10ac160d051027503cdd1')
        ->not->toBe($identityHasher->hash('voter@example.com'))
        ->and($networkHasher->forEmailPurpose('request', 'voter@example.com'))
        ->not->toBe($networkHasher->forEmail('voter@example.com'));
});

it('uses the application key fallback only in local and testing', function (string $environment) {
    $this->app->detectEnvironment(fn (): string => $environment);
    config([
        'app.key' => 'local-app-key',
        'voting.identity_key' => null,
    ]);

    $hash = (new VoterIdentityHasher)->hash('voter@example.com');

    expect($hash)->toHaveLength(64);
})->with(['local', 'testing']);

it('fails closed without a dedicated identity key outside local and testing', function (string $environment) {
    $this->app->detectEnvironment(fn (): string => $environment);
    config([
        'app.key' => 'must-not-be-used',
        'voting.identity_key' => null,
    ]);

    expect(fn () => (new VoterIdentityHasher)->hash('voter@example.com'))
        ->toThrow(LogicException::class, 'dedicated voting identity key');
})->with(['staging', 'production']);
