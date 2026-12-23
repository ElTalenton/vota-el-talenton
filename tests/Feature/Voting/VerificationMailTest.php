<?php

use App\Mail\VotingVerificationCode;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Verification\LaravelMailVerificationCodeSender;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\ProbeVoteVerificationDelivery;
use App\Voting\Verification\SendVoteVerificationEmail;
use App\Voting\Verification\VerificationDelivery;
use App\Voting\Verification\VerificationDeliveryException;
use App\Voting\Verification\VerificationMailerPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailer;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('m', 32)),
        'voting.delivery.mailer' => 'verification',
        'voting.delivery.claim_ttl_seconds' => 60,
        'voting.delivery.job_timeout_seconds' => 15,
        'voting.delivery.claim_safety_margin_seconds' => 1,
        'mail.mailers.verification' => ['transport' => 'smtp', 'timeout' => 15],
        'queue.default' => 'database',
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
});

it('uses an encrypted after-commit probe job without voter data', function () {
    $email = 'probe-target@example.test';
    $code = '907311';
    $publicId = (string) Str::uuid();
    $job = new ProbeVoteVerificationDelivery;
    $queue = new InspectableVerificationQueue;
    $queue->setContainer(app());
    $payload = $queue->inspectPayload($job, 'verification-mail');
    $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $command = $decoded['data']['command'];
    $decrypted = app(Encrypter::class)->decrypt($command);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->queue)->toBe('verification-mail')
        ->and($job->afterCommit)->toBeTrue()
        ->and($job->tries)->toBe(1)
        ->and($payload)->not->toContain($email)->not->toContain($code)->not->toContain($publicId)
        ->and($decrypted)->toContain(ProbeVoteVerificationDelivery::class)
        ->not->toContain($email)->not->toContain($code)->not->toContain($publicId);
});

it('never sends mail or mutates verification state when the probe job runs', function () {
    $verification = mailVerification('probe-no-mail@example.test', '418207', 1);
    $before = $verification->fresh()->getAttributes();
    Mail::fake();

    (new ProbeVoteVerificationDelivery)->handle();

    Mail::assertNothingSent();
    expect($verification->fresh()->getAttributes())->toBe($before);
});

it('dispatches the no-data probe through the production verification queue', function () {
    app()->instance('env', 'production');
    Queue::fake();

    app(LaravelMailVerificationCodeSender::class)->probeDispatch();

    Queue::assertPushedOn('verification-mail', ProbeVoteVerificationDelivery::class);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    app()->instance('env', 'testing');
    Mockery::close();
});

it('uses a dedicated encrypted after-commit job with a ciphertext queue payload', function () {
    $email = 'queue-sentinel@example.test';
    $code = '418207';
    $job = new SendVoteVerificationEmail((string) Str::uuid(), 3, $email, $code);
    $queue = new InspectableVerificationQueue;
    $queue->setContainer(app());
    $payload = $queue->inspectPayload($job, 'verification-mail');
    $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $command = $decoded['data']['command'];
    $decrypted = app(Encrypter::class)->decrypt($command);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->queue)->toBe('verification-mail')
        ->and($job->afterCommit)->toBeTrue()
        ->and($job->tries)->toBe(3)
        ->and($payload)->not->toContain($email)->not->toContain($code)
        ->and($command)->not->toStartWith('O:')
        ->and($decrypted)->toContain(SendVoteVerificationEmail::class)
        ->and($decrypted)->toContain($email)
        ->and($decrypted)->toContain($code);
});

it('fails before dispatch when queue encryption is unavailable', function () {
    app()->instance('env', 'production');
    $container = new Container;
    $queue = new InspectableVerificationQueue;
    $queue->setContainer($container);

    expect(fn () => $queue->inspectPayload(
        new SendVoteVerificationEmail((string) Str::uuid(), 1, 'hidden@example.test', '112233'),
        'verification-mail',
    ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
});

it('renders an ordinary Spanish mailable with code expiry and ignore copy', function () {
    $mail = new VotingVerificationCode('418207', 10);
    $html = $mail->render();

    expect($mail)->not->toBeInstanceOf(ShouldQueue::class)
        ->and($mail->envelope()->subject)->toBe('Tu código para votar en El Talentón 2026')
        ->and($html)->toContain('418207')
        ->toContain('10 minutos')
        ->toContain('ignora este mensaje')
        ->not->toContain('resultados')
        ->not->toContain('una persona');
});

it('marks beta verification mail in both the subject and body', function () {
    $mail = new VotingVerificationCode('418207', 10, true);
    $html = $mail->render();

    expect($mail->envelope()->subject)->toBe('[BETA] Tu código para votar en El Talentón 2026')
        ->and($html)->toContain('ENTORNO BETA · LOS VOTOS NO TIENEN VALIDEZ');
});

it('derives the beta mail marker from the verification voting window', function () {
    app()->instance('env', 'production');
    Mail::fake();
    $window = VotingWindow::query()->create([
        'event_key' => 'talenton-2026-beta',
        'opens_at' => CarbonImmutable::now('UTC')->subHour(),
        'closes_at' => CarbonImmutable::now('UTC')->addHour(),
        'timezone' => 'Atlantic/Canary',
    ]);
    $verification = VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => str_repeat('a', 64),
        'email_encrypted' => 'beta-mail@example.test',
        'flow_token_hash' => str_repeat('b', 64),
        'code_hash' => Hash::make('418207'),
        'ip_hash' => str_repeat('c', 64),
        'expires_at' => CarbonImmutable::now('UTC')->addMinutes(10),
        'last_sent_at' => CarbonImmutable::now('UTC'),
    ]);

    (new SendVoteVerificationEmail($verification->public_id, 1, 'beta-mail@example.test', '418207'))
        ->handle(app(VerificationMailerPolicy::class));

    Mail::assertSent(VotingVerificationCode::class, fn (VotingVerificationCode $mail): bool => $mail->isBeta
        && $mail->envelope()->subject === '[BETA] Tu código para votar en El Talentón 2026');
});

it('no-ops stale out-of-order expired verified and used jobs while retries send the same current code', function () {
    app()->instance('env', 'production');
    Mail::fake();
    $verification = mailVerification('current@example.test', '418207', 2);

    (new SendVoteVerificationEmail($verification->public_id, 1, 'current@example.test', '111111'))->handle(app(VerificationMailerPolicy::class));
    (new SendVoteVerificationEmail($verification->public_id, 2, 'current@example.test', '418207'))->handle(app(VerificationMailerPolicy::class));
    (new SendVoteVerificationEmail($verification->public_id, 2, 'current@example.test', '418207'))->handle(app(VerificationMailerPolicy::class));

    $verification->update(['expires_at' => CarbonImmutable::now('UTC')]);
    (new SendVoteVerificationEmail($verification->public_id, 2, 'current@example.test', '418207'))->handle(app(VerificationMailerPolicy::class));
    $verification->update(['expires_at' => CarbonImmutable::now('UTC')->addMinutes(10), 'verified_at' => now()]);
    (new SendVoteVerificationEmail($verification->public_id, 2, 'current@example.test', '418207'))->handle(app(VerificationMailerPolicy::class));
    $verification->update(['verified_at' => null, 'used_at' => now()]);
    (new SendVoteVerificationEmail($verification->public_id, 2, 'current@example.test', '418207'))->handle(app(VerificationMailerPolicy::class));

    Mail::assertSent(VotingVerificationCode::class, 2);
    Mail::assertSent(VotingVerificationCode::class, fn (VotingVerificationCode $mail): bool => $mail->code === '418207');
});

it('does not steal a nonexpired durable claim owned by another worker', function () {
    app()->instance('env', 'production');
    Mail::fake();
    $verification = mailVerification('owned@example.test', '418207', 2);
    $ownerHash = hash('sha256', 'other-worker-owner');
    $verification->forceFill([
        'delivery_claim_token' => $ownerHash,
        'delivery_claimed_at' => now(),
    ])->save();

    expect(fn () => (new SendVoteVerificationEmail($verification->public_id, 2, 'owned@example.test', '418207'))
        ->handle(app(VerificationMailerPolicy::class)))
        ->toThrow(VerificationDeliveryException::class, 'temporarily unavailable');

    Mail::assertNothingSent();
    expect($verification->fresh()->delivery_claim_token)->toBe($ownerHash)
        ->and($verification->fresh()->delivery_claimed_at)->not->toBeNull();
});

it('uses the same effective claim boundary as resend when configured ttl is too short', function () {
    app()->instance('env', 'production');
    config(['voting.delivery.claim_ttl_seconds' => 1]);
    Mail::fake();
    $verification = mailVerification('effective-worker@example.test', '418207', 2);
    $verification->forceFill([
        'delivery_claim_token' => hash('sha256', 'effective-worker-owner'),
        'delivery_claimed_at' => now()->subSeconds(15),
    ])->save();

    expect(fn () => (new SendVoteVerificationEmail($verification->public_id, 2, 'effective-worker@example.test', '418207'))
        ->handle(app(VerificationMailerPolicy::class)))
        ->toThrow(VerificationDeliveryException::class, 'temporarily unavailable');
    Mail::assertNothingSent();

    $verification->forceFill(['delivery_claimed_at' => now()->subSeconds(16)])->save();
    (new SendVoteVerificationEmail($verification->public_id, 2, 'effective-worker@example.test', '418207'))
        ->handle(app(VerificationMailerPolicy::class));

    Mail::assertSent(VotingVerificationCode::class, 1);
});

it('recovers an expired claim and keeps the durable claim until transport returns', function () {
    app()->instance('env', 'production');
    $verification = mailVerification('claim-recovery@example.test', '418207', 2);
    $verification->forceFill([
        'delivery_claim_token' => hash('sha256', 'expired-owner'),
        'delivery_claimed_at' => now()->subSeconds(61),
    ])->save();
    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('to')->once()->with('claim-recovery@example.test')->andReturnSelf();
    $mailer->shouldReceive('send')->once()->andReturnUsing(function () use ($verification): void {
        $duringSend = $verification->fresh();

        expect($duringSend->delivery_claim_token)->toBeString()->not->toBe('')
            ->and($duringSend->delivery_claimed_at)->not->toBeNull()
            ->and($duringSend->toArray())->not->toHaveKeys(['delivery_claim_token', 'delivery_claimed_at']);
    });
    Mail::shouldReceive('mailer')->with('verification')->once()->andReturn($mailer);

    (new SendVoteVerificationEmail($verification->public_id, 2, 'claim-recovery@example.test', '418207'))
        ->handle(app(VerificationMailerPolicy::class));

    expect($verification->fresh()->delivery_claim_token)->toBeNull()
        ->and($verification->fresh()->delivery_claimed_at)->toBeNull();
});

it('does not clear a delivery claim it no longer owns after transport', function () {
    app()->instance('env', 'production');
    $verification = mailVerification('claim-owner@example.test', '418207', 2);
    $replacementHash = hash('sha256', 'replacement-owner');
    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('to')->once()->andReturnSelf();
    $mailer->shouldReceive('send')->once()->andReturnUsing(function () use ($verification, $replacementHash): void {
        $verification->forceFill([
            'delivery_claim_token' => $replacementHash,
            'delivery_claimed_at' => now(),
        ])->save();
    });
    Mail::shouldReceive('mailer')->with('verification')->once()->andReturn($mailer);

    (new SendVoteVerificationEmail($verification->public_id, 2, 'claim-owner@example.test', '418207'))
        ->handle(app(VerificationMailerPolicy::class));

    expect($verification->fresh()->delivery_claim_token)->toBe($replacementHash)
        ->and($verification->fresh()->delivery_claimed_at)->not->toBeNull();
});

it('normalizes transport exceptions without leaking email code or a previous exception', function () {
    app()->instance('env', 'production');
    $email = 'failure-sentinel@example.test';
    $code = '731904';
    $verification = mailVerification($email, $code, 1);
    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('to')->once()->andReturnSelf();
    $mailer->shouldReceive('send')->once()->andThrow(new RuntimeException($email.' '.$code));
    Mail::shouldReceive('mailer')->with('verification')->once()->andReturn($mailer);

    try {
        (new SendVoteVerificationEmail($verification->public_id, 1, $email, $code))
            ->handle(app(VerificationMailerPolicy::class));
        test()->fail('Expected normalized delivery failure.');
    } catch (VerificationDeliveryException $exception) {
        expect($exception->getMessage())->toBe('Verification email delivery failed.')
            ->not->toContain($email)->not->toContain($code)
            ->and($exception->getPrevious())->toBeNull();
    }
});

it('rejects unsafe dedicated mailer trees and non-production real delivery', function (string $environment, array $mailers) {
    app()->instance('env', $environment);
    config(['mail.mailers' => $mailers]);

    expect(fn () => app(VerificationMailerPolicy::class)->assertSafe())
        ->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
})->with([
    'testing smtp' => ['testing', ['verification' => ['transport' => 'smtp']]],
    'staging smtp' => ['staging', ['verification' => ['transport' => 'smtp']]],
    'production log' => ['production', ['verification' => ['transport' => 'log']]],
    'production array' => ['production', ['verification' => ['transport' => 'array']]],
    'production missing' => ['production', []],
    'production failover reaching log' => ['production', [
        'verification' => ['transport' => 'failover', 'mailers' => ['safe', 'unsafe']],
        'safe' => ['transport' => 'smtp'],
        'unsafe' => ['transport' => 'log'],
    ]],
    'production cyclic tree' => ['production', [
        'verification' => ['transport' => 'roundrobin', 'mailers' => ['cycle']],
        'cycle' => ['transport' => 'failover', 'mailers' => ['verification']],
    ]],
]);

it('allows only a production tree whose every reachable transport is approved', function () {
    app()->instance('env', 'production');
    config(['mail.mailers' => [
        'verification' => ['transport' => 'roundrobin', 'mailers' => ['primary', 'secondary']],
        'primary' => ['transport' => 'smtp', 'timeout' => 15],
        'secondary' => ['transport' => 'postmark', 'timeout' => 15],
    ]]);

    expect(app(VerificationMailerPolicy::class)->assertSafe())->toBe('verification');
});

it('rejects mailer urls before Laravel can override an approved transport', function (array $mailers) {
    app()->instance('env', 'production');
    config([
        'mail.driver' => null,
        'mail.mailers' => $mailers,
    ]);

    expect(fn () => app(VerificationMailerPolicy::class)->assertSafe())
        ->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
})->with([
    'root empty url' => [[
        'verification' => ['transport' => 'smtp', 'url' => '', 'timeout' => 15],
    ]],
    'root log url' => [[
        'verification' => ['transport' => 'smtp', 'url' => 'log://default', 'timeout' => 15],
    ]],
    'root array url' => [[
        'verification' => ['transport' => 'smtp', 'url' => 'array://default', 'timeout' => 15],
    ]],
    'root sendmail url' => [[
        'verification' => ['transport' => 'smtp', 'url' => 'sendmail://default', 'timeout' => 15],
    ]],
    'root smtp url' => [[
        'verification' => ['transport' => 'smtp', 'url' => 'smtp://mail.example.test?timeout=30', 'timeout' => 15],
    ]],
    'failover child url' => [[
        'verification' => ['transport' => 'failover', 'mailers' => ['primary']],
        'primary' => ['transport' => 'smtp', 'url' => 'log://default', 'timeout' => 15],
    ]],
    'failover child empty url' => [[
        'verification' => ['transport' => 'failover', 'mailers' => ['primary']],
        'primary' => ['transport' => 'smtp', 'url' => '', 'timeout' => 15],
    ]],
    'nested roundrobin child url' => [[
        'verification' => ['transport' => 'roundrobin', 'mailers' => ['fallbacks']],
        'fallbacks' => ['transport' => 'failover', 'mailers' => ['primary']],
        'primary' => ['transport' => 'smtp', 'url' => 'array://default', 'timeout' => 15],
    ]],
]);

it('rejects a nonempty legacy mail driver before it can replace the dedicated mailer config', function (string $legacyDriver) {
    app()->instance('env', 'production');
    config([
        'mail.driver' => $legacyDriver,
        'mail.mailers.verification' => ['transport' => 'smtp', 'timeout' => 15],
    ]);

    expect(fn () => app(VerificationMailerPolicy::class)->assertSafe())
        ->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
})->with(['log', 'smtp']);

it('allows explicit verification fields while ignoring unreachable mailer urls', function () {
    app()->instance('env', 'production');
    config([
        'mail.driver' => null,
        'mail.mailers' => [
            'verification' => ['transport' => 'smtp', 'url' => null, 'timeout' => 15],
            'unrelated' => ['transport' => 'smtp', 'url' => 'log://default', 'timeout' => 15],
        ],
    ]);

    expect(app(VerificationMailerPolicy::class)->assertSafe())->toBe('verification');
});

it('rejects production queue drivers that can bypass a durable worker', function (string $driver) {
    app()->instance('env', 'production');
    config([
        'queue.default' => 'unsafe-verification',
        'queue.connections.unsafe-verification' => ['driver' => $driver],
    ]);

    expect(fn () => app(VerificationMailerPolicy::class)->assertSafe())
        ->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
})->with(['sync', 'null', 'deferred', 'background']);

it('rejects a production queue failover tree that reaches a non-worker driver', function () {
    app()->instance('env', 'production');
    config([
        'queue.default' => 'verification-failover',
        'queue.connections.verification-failover' => [
            'driver' => 'failover',
            'connections' => ['database', 'deferred'],
        ],
    ]);

    expect(fn () => app(VerificationMailerPolicy::class)->assertSafe())
        ->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
});

it('accepts a production queue failover tree whose children all require workers', function () {
    app()->instance('env', 'production');
    config([
        'queue.default' => 'verification-failover',
        'queue.connections.verification-failover' => [
            'driver' => 'failover',
            'connections' => ['database', 'redis'],
        ],
    ]);

    expect(app(VerificationMailerPolicy::class)->assertSafe())->toBe('verification');
});

it('applies the same encryption gate to real and probe dispatch', function () {
    app()->instance('env', 'production');
    Queue::fake();
    $sender = app(LaravelMailVerificationCodeSender::class);
    $encrypter = app('encrypter');
    app()->instance('encrypter', new stdClass);

    try {
        expect(fn () => $sender->send(new VerificationDelivery(
            (string) Str::uuid(),
            1,
            'encryption-gate@example.test',
            '118822',
            600,
        )))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.')
            ->and(fn () => $sender->probeDispatch())
            ->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
    } finally {
        app()->instance('encrypter', $encrypter);
    }
});

it('fails closed when a reachable mail transport can outlive the queue job', function () {
    app()->instance('env', 'production');
    config(['mail.mailers.verification' => ['transport' => 'smtp', 'timeout' => 16]]);

    expect(fn () => app(VerificationMailerPolicy::class)->assertSafe())
        ->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
});

it('makes the local cache sender impossible outside local and testing even after config tampering', function () {
    app()->instance('env', 'production');
    config(['voting.delivery.driver' => 'local']);

    $sender = app(LocalVerificationCodeSender::class);

    expect(fn () => $sender->send(new VerificationDelivery(
        (string) Str::uuid(),
        1,
        'local-bypass@example.test',
        '118822',
        600,
    )))->toThrow(LogicException::class, 'unavailable')
        ->and(fn () => $sender->probeDispatch())
        ->toThrow(LogicException::class, 'unavailable');
});

function mailVerification(string $email, string $code, int $generation): VoteVerification
{
    $window = VotingWindow::query()->create([
        'event_key' => 'mail-'.Str::lower(Str::random(8)),
        'opens_at' => CarbonImmutable::now('UTC')->subHour(),
        'closes_at' => CarbonImmutable::now('UTC')->addHour(),
        'timezone' => 'Atlantic/Canary',
    ]);

    return VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => str_repeat('a', 64),
        'email_encrypted' => $email,
        'flow_token_hash' => str_repeat('b', 64),
        'code_hash' => Hash::make($code),
        'ip_hash' => str_repeat('c', 64),
        'expires_at' => CarbonImmutable::now('UTC')->addMinutes(10),
        'code_generation' => $generation,
        'last_sent_at' => CarbonImmutable::now('UTC'),
    ]);
}

class InspectableVerificationQueue extends SyncQueue
{
    public function inspectPayload(object $job, string $queue): string
    {
        if ($job instanceof ShouldBeEncrypted && ! $this->container->bound(Encrypter::class)) {
            throw new VerificationDeliveryException('Verification delivery is unavailable.');
        }

        return $this->createPayload($job, $queue);
    }
}
