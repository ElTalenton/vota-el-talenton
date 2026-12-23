<?php

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Identity\NetworkSignalHasher;
use App\Voting\Identity\VoterIdentityHasher;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\NeutralVerificationControls;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\RequestVerificationResult;
use App\Voting\Verification\RequestVerificationStatus;
use App\Voting\Verification\VerificationCodeSender;
use App\Voting\Verification\VerificationDelivery;
use App\Voting\Verification\VerificationDeliveryException;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('q', 32)),
        'voting.identity_key' => 'verification-quota-parity-test-key',
        'voting.verification.resend_cooldown_seconds' => 60,
        'voting.rate_limits.request_email' => ['max_attempts' => 3, 'decay_minutes' => 15],
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Str::createRandomStringsNormally();
});

it('keeps one prior target hit indistinguishable from fresh real and decoy resend budgets', function () {
    $window = quotaParityWindow();
    $sender = new QuotaParityDeliveryRecorder(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $sender);

    $fresh = quotaParityRequest($window, 'fresh-quota@example.test', ip: '192.0.2.81', session: 'fresh-owner');

    $expired = quotaParityRequest($window, 'history-quota@example.test', ip: '192.0.2.82', session: 'expired-owner');
    VoteVerification::query()->where('public_id', $expired->publicId)->sole()->forceFill([
        'expires_at' => now()->subSecond(),
    ])->save();
    $historical = quotaParityRequest($window, 'history-quota@example.test', ip: '192.0.2.83', session: 'history-owner');

    quotaParityRequest($window, 'decoy-quota@example.test', ip: '192.0.2.84', session: 'decoy-target-owner');
    $neutralInitial = quotaParityRequest(
        $window,
        'decoy-quota@example.test',
        ip: '192.0.2.85',
        session: 'decoy-unrelated',
    );
    $neutral = app(NeutralVerificationControls::class);
    $decoy = $neutral->create($window, Hash::make('123456'));

    expect($fresh->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($historical->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($neutralInitial->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($neutralInitial->publicId)->toBeNull();

    $freshStatuses = [];
    $historicalStatuses = [];
    $neutralStatuses = [];
    $historicalCodeAfterFirstResend = null;

    foreach ([
        '2026-08-13 18:01:00 UTC',
        '2026-08-13 18:02:00 UTC',
        '2026-08-13 18:03:00 UTC',
    ] as $index => $now) {
        CarbonImmutable::setTestNow($now);
        $freshStatuses[] = quotaParityRequest(
            $window,
            'fresh-quota@example.test',
            $fresh->publicId,
            $fresh->flowToken,
            '192.0.2.86',
            'fresh-owner',
        )->status;
        $historicalStatuses[] = quotaParityRequest(
            $window,
            'history-quota@example.test',
            $historical->publicId,
            $historical->flowToken,
            '192.0.2.87',
            'history-owner',
        )->status;
        $neutralStatuses[] = quotaParityNeutralResend(
            $neutral,
            $window,
            $decoy->decoyId,
            '192.0.2.88',
            'decoy-owner-'.$index,
        );

        if ($index === 0) {
            $historicalCodeAfterFirstResend = app(LocalVerificationCodeSender::class)->peek((string) $historical->publicId);
        }
    }

    $expected = [
        RequestVerificationStatus::Accepted,
        RequestVerificationStatus::Accepted,
        RequestVerificationStatus::RateLimited,
    ];
    $historicalVerification = VoteVerification::query()->where('public_id', $historical->publicId)->sole();
    $freshVerification = VoteVerification::query()->where('public_id', $fresh->publicId)->sole();
    $decoyAfter = $neutral->load($decoy->decoyId);
    $targetHash = app(VoterIdentityHasher::class)->hash('decoy-quota@example.test');
    $decoySignals = SecurityEvent::query()
        ->where('verification_public_id', $decoy->decoyId)
        ->pluck('email_hash')
        ->all();

    expect($freshStatuses)->toBe($expected)
        ->and($historicalStatuses)->toBe($expected)
        ->and($neutralStatuses)->toBe($expected)
        ->and($sender->deliveriesFor('history-quota@example.test'))->toBe(3)
        ->and($historicalVerification->code_generation)->toBe(2)
        ->and($freshVerification->code_generation)->toBe(3)
        ->and($decoyAfter?->generation)->toBe(3)
        ->and(app(LocalVerificationCodeSender::class)->peek((string) $historical->publicId))
        ->toBe($historicalCodeAfterFirstResend)
        ->and(quotaParityTargetAttempts('fresh-quota@example.test'))->toBe(3)
        ->and(quotaParityTargetAttempts('history-quota@example.test'))->toBe(4)
        ->and(quotaParityTargetAttempts('decoy-quota@example.test'))->toBe(2)
        ->and(quotaParityFlowAttempts((string) $fresh->flowToken))->toBe(4)
        ->and(quotaParityFlowAttempts((string) $historical->flowToken))->toBe(4)
        ->and(quotaParitySignalAttempts($decoy->surrogateSignal))->toBe(4)
        ->and(json_encode($decoy->toArray()))->not->toContain($targetHash)
        ->and(json_encode($decoySignals))->not->toContain($targetHash)
        ->and($decoySignals)->each->toBe($decoy->surrogateSignal);
});

it('keeps outage recovery parity after the refunded target timer expires', function () {
    config(['voting.rate_limits.request_email.max_attempts' => 2]);
    $window = quotaParityWindow('quota-outage-window');
    $outage = new QuotaParityThrowingSender;
    app()->instance(VerificationCodeSender::class, $outage);
    $ip = '192.0.2.90';

    expect(fn () => quotaParityRequest(
        $window,
        'outage-recovery@example.test',
        ip: $ip,
        session: 'outage-attempt',
    ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');

    app()->instance(VerificationCodeSender::class, app(LocalVerificationCodeSender::class));
    CarbonImmutable::setTestNow('2026-08-13 18:14:00 UTC');
    $recovered = quotaParityRequest(
        $window,
        'outage-recovery@example.test',
        ip: $ip,
        session: 'recovered-owner',
    );
    $targetTimerBeforeExpiry = quotaParityTargetTimer('outage-recovery@example.test');
    quotaParityRequest($window, 'outage-decoy@example.test', ip: '192.0.2.91', session: 'outage-decoy-owner');
    $neutralInitial = quotaParityRequest(
        $window,
        'outage-decoy@example.test',
        ip: '192.0.2.92',
        session: 'outage-decoy-unrelated',
    );
    $neutral = app(NeutralVerificationControls::class);
    $decoy = $neutral->create($window, Hash::make('123456'));

    CarbonImmutable::setTestNow('2026-08-13 18:15:00 UTC');
    $realStatuses = [quotaParityRequest(
        $window,
        'outage-recovery@example.test',
        $recovered->publicId,
        $recovered->flowToken,
        $ip,
        'recovered-owner',
    )->status];
    $neutralStatuses = [quotaParityNeutralResend(
        $neutral,
        $window,
        $decoy->decoyId,
        '192.0.2.92',
        'outage-decoy-resend-one',
    )];

    CarbonImmutable::setTestNow('2026-08-13 18:16:00 UTC');
    $realStatuses[] = quotaParityRequest(
        $window,
        'outage-recovery@example.test',
        $recovered->publicId,
        $recovered->flowToken,
        $ip,
        'recovered-owner',
    )->status;
    $neutralStatuses[] = quotaParityNeutralResend(
        $neutral,
        $window,
        $decoy->decoyId,
        '192.0.2.92',
        'outage-decoy-resend-two',
    );

    expect($neutralInitial->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($realStatuses)->toBe([
            RequestVerificationStatus::Accepted,
            RequestVerificationStatus::RateLimited,
        ])->and($neutralStatuses)->toBe($realStatuses)
        ->and(quotaParityFlowAttempts((string) $recovered->flowToken))->toBe(3)
        ->and(quotaParitySignalAttempts($decoy->surrogateSignal))->toBe(3)
        ->and($targetTimerBeforeExpiry)->toBe(CarbonImmutable::parse('2026-08-13 18:15:00 UTC')->getTimestamp())
        ->and(quotaParityTargetAttempts('outage-recovery@example.test'))->toBe(2)
        ->and(VoteVerification::query()->where('public_id', $recovered->publicId)->sole()->code_generation)->toBe(2)
        ->and($neutral->load($decoy->decoyId)?->generation)->toBe(2);
});

it('charges only a complete owner capability flow', function () {
    config(['voting.rate_limits.request_email.max_attempts' => 2]);
    $window = quotaParityWindow('quota-capability-window');
    $ownerIp = '192.0.2.93';
    $owner = quotaParityRequest(
        $window,
        'capability-quota@example.test',
        ip: $ownerIp,
        session: 'capability-owner',
    );
    $wrongToken = str_repeat('w', 64);

    $halfPair = quotaParityRequest(
        $window,
        'capability-quota@example.test',
        $owner->publicId,
        null,
        '192.0.2.94',
        'half-capability',
    );
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $wrong = quotaParityRequest(
        $window,
        'capability-quota@example.test',
        $owner->publicId,
        $wrongToken,
        '192.0.2.95',
        'wrong-capability',
    );
    $accepted = quotaParityRequest(
        $window,
        'capability-quota@example.test',
        $owner->publicId,
        $owner->flowToken,
        $ownerIp,
        'capability-owner',
    );
    CarbonImmutable::setTestNow('2026-08-13 18:02:00 UTC');
    $limited = quotaParityRequest(
        $window,
        'capability-quota@example.test',
        $owner->publicId,
        $owner->flowToken,
        $ownerIp,
        'capability-owner',
    );
    $event = SecurityEvent::query()->where('event_type', SecurityEventType::RateLimited)->sole();
    $targetHash = app(VoterIdentityHasher::class)->hash('capability-quota@example.test');
    $flowSignal = quotaParityFlowSignal((string) $owner->flowToken);

    expect($halfPair->status)->toBe(RequestVerificationStatus::SessionExpired)
        ->and($wrong->status)->toBe(RequestVerificationStatus::SessionExpired)
        ->and($accepted->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($limited->status)->toBe(RequestVerificationStatus::RateLimited)
        ->and(quotaParityTargetAttempts('capability-quota@example.test'))->toBe(2)
        ->and(quotaParityFlowAttempts((string) $owner->flowToken))->toBe(3)
        ->and(quotaParityFlowAttempts($wrongToken))->toBe(1)
        ->and($event->email_hash)->toBe($flowSignal)
        ->not->toBe((string) $owner->flowToken)
        ->not->toBe($targetHash);
});

it('enters cooldown without rotating when the target delivery quota is exhausted', function () {
    $window = quotaParityWindow('quota-target-delivery-window');
    $sender = new QuotaParityDeliveryRecorder(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $sender);
    $email = 'target-delivery-limit@example.test';
    $ownerIp = '192.0.2.97';
    $owner = quotaParityRequest($window, $email, ip: $ownerIp, session: 'target-limit-owner');
    quotaParityRequest($window, $email, ip: '192.0.2.98', session: 'target-limit-neutral-one');
    quotaParityRequest($window, $email, ip: '192.0.2.99', session: 'target-limit-neutral-two');
    $verification = VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $codeBefore = app(LocalVerificationCodeSender::class)->peek((string) $owner->publicId);
    $hashBefore = $verification->code_hash;

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $accepted = quotaParityRequest(
        $window,
        $email,
        $owner->publicId,
        $owner->flowToken,
        $ownerIp,
        'target-limit-owner',
    );
    $afterAccepted = $verification->fresh();
    $cooldown = quotaParityRequest(
        $window,
        $email,
        $owner->publicId,
        $owner->flowToken,
        $ownerIp,
        'target-limit-owner',
    );

    expect($accepted->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($accepted->publicId)->toBe($owner->publicId)
        ->and($cooldown->status)->toBe(RequestVerificationStatus::Cooldown)
        ->and($cooldown->retryAfterSeconds)->toBe(60)
        ->and($afterAccepted->code_generation)->toBe(1)
        ->and($afterAccepted->code_hash)->toBe($hashBefore)
        ->and(app(LocalVerificationCodeSender::class)->peek((string) $owner->publicId))->toBe($codeBefore)
        ->and($sender->deliveriesFor($email))->toBe(1)
        ->and($sender->probeCount())->toBe(3)
        ->and(quotaParityTargetAttempts($email))->toBe(4)
        ->and(quotaParityFlowAttempts((string) $owner->flowToken))->toBe(3);
});

it('performs one cryptographic code hash when an accepted resend suppresses delivery', function () {
    $window = quotaParityWindow('quota-suppressed-work-window');
    $sender = new QuotaParityDeliveryRecorder(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $sender);
    $email = 'suppressed-work@example.test';
    $owner = quotaParityRequest($window, $email, session: 'suppressed-work-owner');
    quotaParityRequest($window, $email, ip: '192.0.2.101', session: 'suppressed-work-neutral-one');
    quotaParityRequest($window, $email, ip: '192.0.2.102', session: 'suppressed-work-neutral-two');
    $verification = VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $before = collect($verification->getAttributes())->except(['last_sent_at', 'updated_at'])->all();
    $deliveredCode = app(LocalVerificationCodeSender::class)->peek((string) $owner->publicId);
    $dummyValues = [];
    Hash::partialMock()
        ->shouldReceive('make')
        ->once()
        ->andReturnUsing(function (string $value) use (&$dummyValues): string {
            $dummyValues[] = $value;

            return 'discarded-dummy-hash';
        });

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $result = quotaParityRequest(
        $window,
        $email,
        $owner->publicId,
        $owner->flowToken,
        '192.0.2.100',
        'suppressed-work-owner',
    );
    $after = $verification->fresh();
    $eventPayload = SecurityEvent::query()->get()->map(
        fn (SecurityEvent $event): array => $event->getAttributes(),
    )->toJson();

    expect($result->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($dummyValues)->toHaveCount(1)
        ->and($dummyValues[0])->toMatch('/^[0-9]{6}$/')
        ->and(collect($after->getAttributes())->except(['last_sent_at', 'updated_at'])->all())->toBe($before)
        ->and(app(LocalVerificationCodeSender::class)->peek((string) $owner->publicId))->toBe($deliveredCode)
        ->and($sender->deliveriesFor($email))->toBe(1)
        ->and($sender->probeCount())->toBe(3)
        ->and($eventPayload)->not->toContain($dummyValues[0])
        ->and(json_encode($result))->not->toContain($dummyValues[0]);
});

it('performs one cryptographic code hash before every successful initial delivery boundary', function (string $scenario) {
    if ($scenario === 'email-limited') {
        config(['voting.rate_limits.request_email.max_attempts' => 1]);
    }

    $window = quotaParityWindow('quota-initial-work-'.$scenario);
    $email = 'initial-work-'.$scenario.'@example.test';
    $owner = $scenario === 'fresh'
        ? null
        : quotaParityRequest($window, $email, session: 'initial-work-owner-'.$scenario);
    $ownerVerification = $owner === null
        ? null
        : VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $ownerBefore = $ownerVerification?->getAttributes();
    $sender = new QuotaParityDeliveryRecorder(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $sender);
    $generatedValues = [];
    $generatedHashes = [];
    Hash::partialMock()
        ->shouldReceive('make')
        ->once()
        ->andReturnUsing(function (string $value) use (&$generatedValues, &$generatedHashes, $scenario): string {
            $generatedValues[] = $value;
            $generatedHashes[] = 'private-initial-hash-'.$scenario;

            return $generatedHashes[0];
        });

    $result = quotaParityRequest(
        $window,
        $email,
        ip: '192.0.2.110',
        session: 'initial-work-request-'.$scenario,
    );
    $serializedResult = json_encode($result);
    $serializedEvents = SecurityEvent::query()->get()->map->getAttributes()->toJson();

    expect($result->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($generatedValues)->toHaveCount(1)
        ->and($generatedValues[0])->toMatch('/^[0-9]{6}$/')
        ->and($generatedHashes)->toHaveCount(1)
        ->and($serializedResult)->not->toContain($generatedValues[0])
        ->and($serializedResult)->not->toContain($generatedHashes[0])
        ->and($serializedEvents)->not->toContain($generatedValues[0])
        ->and($serializedEvents)->not->toContain($generatedHashes[0])
        ->and($sender->totalDeliveries())->toBe($scenario === 'fresh' ? 1 : 0)
        ->and($sender->probeCount())->toBe($scenario === 'fresh' ? 0 : 1);

    if ($ownerVerification instanceof VoteVerification) {
        expect($result->publicId)->toBeNull()
            ->and($result->flowToken)->toBeNull()
            ->and($ownerVerification->fresh()->getAttributes())->toBe($ownerBefore);
    } else {
        expect($result->publicId)->not->toBeNull()
            ->and($result->flowToken)->not->toBeNull();
    }
})->with(['fresh', 'active', 'email-limited']);

it('performs one cryptographic code hash before every failing initial delivery boundary', function (string $scenario) {
    if ($scenario === 'email-limited') {
        config(['voting.rate_limits.request_email.max_attempts' => 1]);
    }

    $window = quotaParityWindow('quota-initial-failure-work-'.$scenario);
    $email = 'initial-failure-work-'.$scenario.'@example.test';
    $owner = $scenario === 'fresh'
        ? null
        : quotaParityRequest($window, $email, session: 'initial-failure-owner-'.$scenario);
    $ownerVerification = $owner === null
        ? null
        : VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $ownerBefore = $ownerVerification?->getAttributes();
    $sender = new QuotaParityDeliveryRecorder(new QuotaParityThrowingSender);
    app()->instance(VerificationCodeSender::class, $sender);
    $generatedValues = [];
    $generatedHashes = [];
    $hash = Hash::partialMock();
    $hash
        ->shouldReceive('make')
        ->once()
        ->andReturnUsing(function (string $value) use (&$generatedValues, &$generatedHashes): string {
            $generatedValues[] = $value;
            $generatedHashes[] = password_hash($value, PASSWORD_BCRYPT, ['cost' => 4]);

            return $generatedHashes[0];
        });
    $hash->shouldNotReceive('check');
    $exception = null;

    try {
        quotaParityRequest(
            $window,
            $email,
            ip: '192.0.2.111',
            session: 'initial-failure-request-'.$scenario,
        );
    } catch (Throwable $caught) {
        $exception = $caught;
    }

    $serializedEvents = SecurityEvent::query()->get()->map->getAttributes()->toJson();

    expect($exception)->toBeInstanceOf(VerificationDeliveryException::class)
        ->and($exception?->getMessage())->toBe('Verification delivery is unavailable.')
        ->and($exception?->getPrevious())->toBeNull()
        ->and($generatedValues)->toHaveCount(1)
        ->and($generatedValues[0])->toMatch('/^[0-9]{6}$/')
        ->and($generatedHashes)->toHaveCount(1)
        ->and($serializedEvents)->not->toContain($generatedValues[0])
        ->and($serializedEvents)->not->toContain($generatedHashes[0])
        ->and($sender->totalDeliveries())->toBe($scenario === 'fresh' ? 1 : 0)
        ->and($sender->probeCount())->toBe($scenario === 'fresh' ? 0 : 1);

    if ($ownerVerification instanceof VoteVerification) {
        expect($ownerVerification->fresh()->getAttributes())->toBe($ownerBefore);
    } else {
        $failed = VoteVerification::query()->sole();

        expect($failed->active_slot)->toBeNull()
            ->and($failed->email_encrypted)->toBeNull()
            ->and($failed->flow_token_hash)->toBeNull()
            ->and($failed->code_hash)->toBeNull();
    }
})->with(['fresh', 'active', 'email-limited']);

it('normalizes and rolls back dummy hash failures exactly like real resend hash failures', function () {
    $window = quotaParityWindow('quota-hash-failure-window');
    $suppressedEmail = 'suppressed-hash-failure@example.test';
    $suppressed = quotaParityRequest($window, $suppressedEmail, session: 'suppressed-hash-owner');
    quotaParityRequest($window, $suppressedEmail, ip: '192.0.2.104', session: 'suppressed-hash-neutral-one');
    quotaParityRequest($window, $suppressedEmail, ip: '192.0.2.105', session: 'suppressed-hash-neutral-two');
    $realEmail = 'real-hash-failure@example.test';
    $real = quotaParityRequest($window, $realEmail, ip: '192.0.2.106', session: 'real-hash-owner');
    $suppressedVerification = VoteVerification::query()->where('public_id', $suppressed->publicId)->sole();
    $realVerification = VoteVerification::query()->where('public_id', $real->publicId)->sole();
    $suppressedBefore = $suppressedVerification->getAttributes();
    $realBefore = $realVerification->getAttributes();
    $eventCount = SecurityEvent::query()->count();
    $hashedValues = [];
    Hash::partialMock()
        ->shouldReceive('make')
        ->twice()
        ->andReturnUsing(function (string $value) use (&$hashedValues): never {
            $hashedValues[] = $value;

            throw new RuntimeException('dummy-hash-sentinel');
        });

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $suppressedException = null;
    $realException = null;

    try {
        quotaParityRequest(
            $window,
            $suppressedEmail,
            $suppressed->publicId,
            $suppressed->flowToken,
            '192.0.2.103',
            'suppressed-hash-owner',
        );
    } catch (Throwable $exception) {
        $suppressedException = $exception;
    }

    try {
        quotaParityRequest(
            $window,
            $realEmail,
            $real->publicId,
            $real->flowToken,
            '192.0.2.106',
            'real-hash-owner',
        );
    } catch (Throwable $exception) {
        $realException = $exception;
    }

    expect($suppressedException)->toBeInstanceOf(VerificationDeliveryException::class)
        ->and($realException)->toBeInstanceOf(VerificationDeliveryException::class)
        ->and($suppressedException?->getMessage())->toBe('Verification delivery is unavailable.')
        ->and($realException?->getMessage())->toBe('Verification delivery is unavailable.')
        ->and($suppressedException?->getPrevious())->toBeNull()
        ->and($realException?->getPrevious())->toBeNull()
        ->and($hashedValues)->toHaveCount(2)
        ->and($hashedValues)->each->toMatch('/^[0-9]{6}$/')
        ->and($suppressedVerification->fresh()->getAttributes())->toBe($suppressedBefore)
        ->and($realVerification->fresh()->getAttributes())->toBe($realBefore)
        ->and(SecurityEvent::query()->count())->toBe($eventCount)
        ->and(json_encode(SecurityEvent::query()->get()->map->getAttributes()))->not->toContain('dummy-hash-sentinel');
});

it('fails closed and abandons a new capability when its flow budget cannot be seeded', function () {
    $window = quotaParityWindow('quota-seed-failure-window');
    $fixedFlowToken = str_repeat('f', 64);
    Str::createRandomStringsUsing(
        fn (int $length): string => $length === 64 ? $fixedFlowToken : str_repeat('n', $length),
    );
    $flowSignal = quotaParityFlowSignal($fixedFlowToken);
    $flowEmailKey = quotaParitySignalKey($flowSignal);
    $seedLock = Cache::lock('voting:rate-lock:'.hash('sha256', $flowEmailKey), 5);
    expect($seedLock->get())->toBeTrue();
    $sender = new QuotaParityDeliveryRecorder(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $sender);

    try {
        expect(fn () => quotaParityRequest(
            $window,
            'seed-failure@example.test',
            ip: '192.0.2.96',
            session: 'seed-failure-owner',
        ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
    } finally {
        $seedLock->release();
        Str::createRandomStringsNormally();
    }

    $abandoned = VoteVerification::query()->sole();

    expect($sender->totalDeliveries())->toBe(0)
        ->and($sender->probeCount())->toBe(0)
        ->and($abandoned->active_slot)->toBeNull()
        ->and($abandoned->email_encrypted)->toBeNull()
        ->and($abandoned->flow_token_hash)->toBeNull()
        ->and($abandoned->code_hash)->toBeNull()
        ->and(quotaParityTargetAttempts('seed-failure@example.test'))->toBe(0)
        ->and(quotaParityFlowAttempts($fixedFlowToken))->toBe(0);
});

function quotaParityRequest(
    VotingWindow $window,
    string $email,
    ?string $publicId = null,
    ?string $flowToken = null,
    string $ip = '192.0.2.80',
    string $session = 'quota-parity-session',
): RequestVerificationResult {
    return app(RequestVerificationCode::class)->execute(
        $window,
        $email,
        $publicId,
        $flowToken,
    );
}

function quotaParityNeutralResend(
    NeutralVerificationControls $controls,
    VotingWindow $window,
    string $decoyId,
    string $ip,
    string $session,
): RequestVerificationStatus {
    $result = $controls->resend(
        $window,
        $decoyId,
    );

    return $result->status instanceof RequestVerificationStatus
        ? $result->status
        : RequestVerificationStatus::SessionExpired;
}

function quotaParityFlowSignal(string $flowToken): string
{
    return hash_hmac(
        'sha256',
        'rate-limit-request-flow:v1'."\0".$flowToken,
        (string) config('voting.identity_key'),
    );
}

function quotaParitySignalKey(string $signal): string
{
    return 'voting:request:email:'.app(NetworkSignalHasher::class)->forEmailPurpose('request', $signal);
}

function quotaParitySignalAttempts(string $signal): int
{
    return (int) app(CacheRateLimiter::class)->attempts(quotaParitySignalKey($signal));
}

function quotaParityFlowAttempts(string $flowToken): int
{
    return quotaParitySignalAttempts(quotaParityFlowSignal($flowToken));
}

function quotaParityTargetAttempts(string $email): int
{
    return quotaParitySignalAttempts(app(VoterIdentityHasher::class)->hash($email));
}

function quotaParityTargetTimer(string $email): int
{
    $signal = app(VoterIdentityHasher::class)->hash($email);

    return (int) Cache::get(quotaParitySignalKey($signal).':timer');
}

function quotaParityWindow(string $eventKey = 'quota-parity-window'): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $eventKey,
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}

final class QuotaParityDeliveryRecorder implements VerificationCodeSender
{
    /** @var list<VerificationDelivery> */
    private array $deliveries = [];

    private int $probes = 0;

    public function __construct(private readonly VerificationCodeSender $delegate) {}

    public function send(VerificationDelivery $delivery): void
    {
        $this->deliveries[] = $delivery;
        $this->delegate->send($delivery);
    }

    public function probeDispatch(): void
    {
        $this->probes++;
        $this->delegate->probeDispatch();
    }

    public function deliveriesFor(string $email): int
    {
        return count(array_filter(
            $this->deliveries,
            fn (VerificationDelivery $delivery): bool => $delivery->normalizedEmail === $email,
        ));
    }

    public function totalDeliveries(): int
    {
        return count($this->deliveries);
    }

    public function probeCount(): int
    {
        return $this->probes;
    }
}

final class QuotaParityThrowingSender implements VerificationCodeSender
{
    public function send(VerificationDelivery $delivery): void
    {
        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }

    public function probeDispatch(): void
    {
        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }
}
