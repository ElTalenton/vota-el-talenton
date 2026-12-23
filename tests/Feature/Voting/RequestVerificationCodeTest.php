<?php

use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Models\VotingWindow;
use App\Voting\Antibot\BotChallenge;
use App\Voting\Identity\NetworkSignalHasher;
use App\Voting\Identity\VoterIdentityHasher;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\RequestVerificationCode;
use App\Voting\Verification\RequestVerificationStatus;
use App\Voting\Verification\VerificationCodeSender;
use App\Voting\Verification\VerificationDelivery;
use App\Voting\Verification\VerificationDeliveryException;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('r', 32)),
        'voting.identity_key' => 'task-three-test-identity-key',
        'voting.rate_limits.request_email' => ['max_attempts' => 3, 'decay_minutes' => 15],
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('persists only hashes for the code and flow secret while retaining encrypted email temporarily', function () {
    $result = requestTaskThreeCode(requestWindow(), 'Voter@example.com');
    $verification = VoteVerification::query()->where('public_id', $result->publicId)->sole();
    $stored = DB::table('vote_verifications')->where('id', $verification->id)->first();
    $code = app(LocalVerificationCodeSender::class)->peek($result->publicId);

    expect($result->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($result->flowToken)->toBeString()->not->toBe('')
        ->and($stored?->code_hash)->not->toBe($code)
        ->and(Hash::check((string) $code, (string) $stored?->code_hash))->toBeTrue()
        ->and($stored?->flow_token_hash)->not->toBe($result->flowToken)
        ->and($stored?->email_encrypted)->not->toContain('voter@example.com')
        ->and($verification->email_encrypted)->toBe('voter@example.com')
        ->and((string) $code)->toMatch('/^[0-9]{6}$/');
});

it('resends after cooldown with one newer generation and invalidates the old code', function () {
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'resend@example.com');
    $oldCode = app(LocalVerificationCodeSender::class)->peek($first->publicId);

    $cooldown = requestTaskThreeCode($window, 'resend@example.com', $first->publicId, $first->flowToken);
    expect($cooldown->status)->toBe(RequestVerificationStatus::Cooldown);

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $resent = requestTaskThreeCode($window, 'resend@example.com', $first->publicId, $first->flowToken);
    $verification = VoteVerification::query()->where('public_id', $first->publicId)->sole();
    $newCode = app(LocalVerificationCodeSender::class)->peek($first->publicId);

    expect($resent->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($resent->publicId)->toBe($first->publicId)
        ->and($resent->flowToken)->toBe($first->flowToken)
        ->and($verification->code_generation)->toBe(2)
        ->and($verification->resend_count)->toBe(1)
        ->and($verification->attempt_count)->toBe(0)
        ->and($newCode)->not->toBe($oldCode)
        ->and(Hash::check((string) $oldCode, (string) $verification->code_hash))->toBeFalse()
        ->and(Hash::check((string) $newCode, (string) $verification->code_hash))->toBeTrue();
});

it('keeps an unexpired pending capability private while charging neutral initial requests to the limit', function () {
    config(['voting.rate_limits.request_email.max_attempts' => 3]);
    $deliverySpy = new RequestVerificationDeliverySpy(app(LocalVerificationCodeSender::class));
    app()->instance(VerificationCodeSender::class, $deliverySpy);
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'single-active@example.com');
    $oldCode = app(LocalVerificationCodeSender::class)->peek($first->publicId);
    $before = VoteVerification::query()->sole();

    $neutral = requestTaskThreeCode(
        $window,
        'single-active@example.com',
    );
    $afterNeutral = $before->fresh();
    $deliveriesAfterNeutral = $deliverySpy->count();
    $codeAfterNeutral = app(LocalVerificationCodeSender::class)->peek($first->publicId);

    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $ownerResend = requestTaskThreeCode(
        $window,
        'single-active@example.com',
        $first->publicId,
        $first->flowToken, );
    $afterOwnerResend = $before->fresh();
    $neutralAfterLimit = requestTaskThreeCode(
        $window,
        'single-active@example.com',
    );

    expect($neutral->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($neutral->publicId)->toBeNull()
        ->and($neutral->flowToken)->toBeNull()
        ->and($deliveriesAfterNeutral)->toBe(1)
        ->and($deliverySpy->probeCount())->toBe(2)
        ->and(VoteVerification::query()->count())->toBe(1)
        ->and($afterNeutral->public_id)->toBe($before->public_id)
        ->and($afterNeutral->flow_token_hash)->toBe($before->flow_token_hash)
        ->and($afterNeutral->code_hash)->toBe($before->code_hash)
        ->and($afterNeutral->code_generation)->toBe($before->code_generation)
        ->and($afterNeutral->last_sent_at->equalTo($before->last_sent_at))->toBeTrue()
        ->and($codeAfterNeutral)->toBe($oldCode)
        ->and($ownerResend->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($ownerResend->publicId)->toBe($first->publicId)
        ->and($ownerResend->flowToken)->toBe($first->flowToken)
        ->and($afterOwnerResend->code_generation)->toBe(2)
        ->and($afterOwnerResend->flow_token_hash)->toBe($before->flow_token_hash)
        ->and($deliverySpy->count())->toBe(2)
        ->and($neutralAfterLimit->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($neutralAfterLimit->publicId)->toBeNull()
        ->and($neutralAfterLimit->flowToken)->toBeNull();
});

it('surfaces delivery unavailability for a neutral active flow without mutating the owner capability', function () {
    $window = requestWindow();
    $owner = requestTaskThreeCode($window, 'active-dispatch@example.com');
    $verification = VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $before = $verification->getAttributes();
    $sender = new RequestVerificationThrowingSender;
    app()->instance(VerificationCodeSender::class, $sender);

    expect(fn () => requestTaskThreeCode(
        $window,
        'active-dispatch@example.com',
    ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');

    expect($sender->delivery)->toBeNull()
        ->and($sender->probeCount)->toBe(1)
        ->and(requestEmailRateAttempts('active-dispatch@example.com'))->toBe(1)
        ->and($verification->fresh()->getAttributes())->toBe($before);
});

it('surfaces the same delivery failure for an email-limited neutral request', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
    ]);
    $window = requestWindow();
    $owner = requestTaskThreeCode(
        $window,
        'limited-dispatch@example.com',
    );
    $verification = VoteVerification::query()->where('public_id', $owner->publicId)->sole();
    $before = $verification->getAttributes();
    $sender = new RequestVerificationThrowingSender;
    app()->instance(VerificationCodeSender::class, $sender);

    expect(fn () => requestTaskThreeCode(
        $window,
        'limited-dispatch@example.com',
    ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');

    expect(fn () => requestTaskThreeCode(
        $window,
        'limited-dispatch@example.com',
    ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');

    expect($sender->sendCount)->toBe(0)
        ->and($sender->probeCount)->toBe(2)
        ->and(requestEmailRateAttempts('limited-dispatch@example.com'))->toBe(3)
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::RateLimited)->count())->toBe(1)
        ->and($verification->fresh()->getAttributes())->toBe($before)
        ->and(VoteVerification::query()->where('active_slot', 1)->count())->toBe(1);
});

it('refunds allowed initial email failures without retaining network state', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 50, 'decay_minutes' => 15],
    ]);
    $window = requestWindow();
    $sender = new RequestVerificationThrowingSender;
    app()->instance(VerificationCodeSender::class, $sender);
    $email = 'bounded-outage@example.com';
    foreach (range(1, 2) as $attempt) {
        expect(fn () => requestTaskThreeCode(
            $window,
            $email,
        ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');
    }

    expect(fn () => requestTaskThreeCode(
        $window,
        $email,
    ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');

    expect($sender->sendCount)->toBe(3)
        ->and(requestEmailRateAttempts($email))->toBe(0)
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::RateLimited)->count())->toBe(0);
});

it('does not refund an owner resend when its delivery fails', function () {
    config([
        'voting.rate_limits.request_email.max_attempts' => 50,
    ]);
    $window = requestWindow();
    $email = 'owner-resend-failure@example.com';
    $owner = requestTaskThreeCode($window, $email);
    CarbonImmutable::setTestNow('2026-08-13 18:01:00 UTC');
    $sender = new RequestVerificationThrowingSender;
    app()->instance(VerificationCodeSender::class, $sender);

    expect(fn () => requestTaskThreeCode(
        $window,
        $email,
        $owner->publicId,
        $owner->flowToken, ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');

    expect($sender->sendCount)->toBe(1)
        ->and(requestEmailRateAttempts($email))->toBe(2);
});

it('enforces one active slot per voting window and email hash in the database', function () {
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'constraint@example.com');
    $verification = VoteVerification::query()->where('public_id', $first->publicId)->sole();

    expect(Schema::hasColumns('vote_verifications', [
        'active_slot',
        'delivery_claim_token',
        'delivery_claimed_at',
    ]))->toBeTrue();

    expect(fn () => VoteVerification::query()->create([
        'voting_window_id' => $window->id,
        'public_id' => (string) Str::uuid(),
        'email_hash' => $verification->email_hash,
        'email_encrypted' => 'constraint@example.com',
        'flow_token_hash' => str_repeat('a', 64),
        'code_hash' => Hash::make('123456'),
        'ip_hash' => str_repeat('b', 64),
        'expires_at' => now()->addMinutes(10),
        'last_sent_at' => now(),
        'active_slot' => 1,
    ]))->toThrow(QueryException::class);
});

it('returns a neutral accepted result without rotating an existing verified flow', function () {
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'review-safe@example.com');
    $verification = VoteVerification::query()->where('public_id', $first->publicId)->sole();
    $verification->update(['verified_at' => now()]);
    $before = $verification->fresh();

    $second = requestTaskThreeCode($window, 'review-safe@example.com');
    $after = $verification->fresh();

    expect($second->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($second->publicId)->toBeNull()
        ->and($second->flowToken)->toBeNull()
        ->and(VoteVerification::query()->count())->toBe(1)
        ->and($after->flow_token_hash)->toBe($before->flow_token_hash)
        ->and($after->code_hash)->toBe($before->code_hash)
        ->and($after->code_generation)->toBe($before->code_generation);
});

it('releases an expired verified flow immediately so a new code can be requested', function () {
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'expired-review@example.com');
    $expired = VoteVerification::query()->where('public_id', $first->publicId)->sole();
    $expired->forceFill([
        'verified_at' => now()->subMinute(),
        'expires_at' => now()->subSecond(),
    ])->save();

    $replacement = requestTaskThreeCode($window, 'expired-review@example.com');

    expect($replacement->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($replacement->publicId)->not->toBeNull()->not->toBe($first->publicId)
        ->and($replacement->flowToken)->not->toBeNull()
        ->and($expired->fresh()->active_slot)->toBeNull()
        ->and($expired->fresh()->email_encrypted)->toBeNull()
        ->and($expired->fresh()->flow_token_hash)->toBeNull()
        ->and(VoteVerification::query()->where('active_slot', 1)->count())->toBe(1);
});

it('minimizes an expired pending capability before creating a replacement flow', function () {
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'expired-pending@example.com');
    $expired = VoteVerification::query()->where('public_id', $first->publicId)->sole();
    $expired->forceFill([
        'expires_at' => now()->subSecond(),
        'delivery_claim_token' => hash('sha256', 'expired-delivery-claim'),
        'delivery_claimed_at' => now()->subMinute(),
    ])->save();

    $replacement = requestTaskThreeCode(
        $window,
        'expired-pending@example.com',
    );
    $minimized = $expired->fresh();

    expect($replacement->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($replacement->publicId)->not->toBeNull()->not->toBe($first->publicId)
        ->and($replacement->flowToken)->not->toBeNull()
        ->and($minimized->active_slot)->toBeNull()
        ->and($minimized->email_encrypted)->toBeNull()
        ->and($minimized->flow_token_hash)->toBeNull()
        ->and($minimized->code_hash)->toBeNull()
        ->and($minimized->ip_hash)->toBeNull()
        ->and($minimized->delivery_claim_token)->toBeNull()
        ->and($minimized->delivery_claimed_at)->toBeNull()
        ->and(VoteVerification::query()->where('active_slot', 1)->count())->toBe(1);
});

it('abandons only the exact initial capability when delivery throws so a retry can recover', function () {
    $sender = new RequestVerificationThrowingSender;
    app()->instance(VerificationCodeSender::class, $sender);
    $window = requestWindow();

    expect(fn () => requestTaskThreeCode(
        $window,
        'delivery-failure@example.com', ))->toThrow(VerificationDeliveryException::class, 'Verification delivery is unavailable.');

    $abandoned = VoteVerification::query()->sole();

    expect($abandoned->public_id)->toBe($sender->delivery?->publicId)
        ->and($abandoned->active_slot)->toBeNull()
        ->and($abandoned->email_encrypted)->toBeNull()
        ->and($abandoned->flow_token_hash)->toBeNull()
        ->and($abandoned->code_hash)->toBeNull()
        ->and($abandoned->ip_hash)->toBeNull()
        ->and($abandoned->delivery_claim_token)->toBeNull()
        ->and($abandoned->delivery_claimed_at)->toBeNull();

    app()->instance(VerificationCodeSender::class, app(LocalVerificationCodeSender::class));
    $retry = requestTaskThreeCode(
        $window,
        'delivery-failure@example.com',
    );

    expect($retry->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($retry->publicId)->not->toBeNull()->not->toBe($abandoned->public_id)
        ->and($retry->flowToken)->not->toBeNull()
        ->and(VoteVerification::query()->where('active_slot', 1)->count())->toBe(1);
});

it('does not abandon a newer generation when a dispatch exception is ambiguous', function () {
    $newFlowHash = hash('sha256', 'newer-owner-flow');
    $newCodeHash = Hash::make('654321');
    $sender = new RequestVerificationThrowingSender(
        function (VerificationDelivery $delivery) use ($newFlowHash, $newCodeHash): void {
            VoteVerification::query()
                ->where('public_id', $delivery->publicId)
                ->sole()
                ->forceFill([
                    'flow_token_hash' => $newFlowHash,
                    'code_hash' => $newCodeHash,
                    'code_generation' => $delivery->generation + 1,
                    'resend_count' => 1,
                    'last_sent_at' => now()->addMinute(),
                ])->save();
        },
    );
    app()->instance(VerificationCodeSender::class, $sender);
    $hash = Hash::partialMock();
    $hash->shouldReceive('make')->once()->andReturn('initial-generation-hash');
    $hash->shouldNotReceive('check');

    expect(fn () => requestTaskThreeCode(
        requestWindow(),
        'ambiguous-dispatch@example.com', ))->toThrow(VerificationDeliveryException::class);

    $current = VoteVerification::query()->sole();

    expect($current->active_slot)->toBe(1)
        ->and($current->flow_token_hash)->toBe($newFlowHash)
        ->and($current->code_hash)->toBe($newCodeHash)
        ->and($current->code_generation)->toBe(2)
        ->and($current->resend_count)->toBe(1)
        ->and($current->email_encrypted)->toBe('ambiguous-dispatch@example.com');
});

it('preserves the sanitized delivery exception when exact cleanup fails', function () {
    app()->instance(VerificationCodeSender::class, new RequestVerificationThrowingSender);
    $window = requestWindow();

    DB::unprepared(<<<'SQL'
        CREATE TRIGGER request_verification_cleanup_failure
        BEFORE UPDATE ON vote_verifications
        WHEN NEW.active_slot IS NULL
        BEGIN
            SELECT RAISE(ABORT, 'sentinel-cleanup-detail');
        END;
        SQL);

    try {
        requestTaskThreeCode(
            $window,
            'cleanup-failure@example.com', );
        test()->fail('Expected normalized delivery failure.');
    } catch (Throwable $exception) {
        expect($exception)->toBeInstanceOf(VerificationDeliveryException::class)
            ->and($exception->getMessage())->toBe('Verification delivery is unavailable.')
            ->not->toContain('cleanup-failure@example.com')
            ->not->toContain('sentinel-cleanup-detail')
            ->and($exception->getPrevious())->toBeNull()
            ->and(VoteVerification::query()->sole()->active_slot)->toBe(1);
    } finally {
        DB::unprepared('DROP TRIGGER request_verification_cleanup_failure');
    }
});

it('does not resend while a durable delivery claim is active but recovers an expired claim', function () {
    config(['voting.delivery.claim_ttl_seconds' => 60]);
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'claimed@example.com');
    $verification = VoteVerification::query()->where('public_id', $first->publicId)->sole();
    $verification->forceFill([
        'last_sent_at' => now()->subMinutes(2),
        'delivery_claim_token' => hash('sha256', 'active-owner'),
        'delivery_claimed_at' => now(),
    ])->save();

    $blocked = requestTaskThreeCode($window, 'claimed@example.com', $first->publicId, $first->flowToken);
    expect($blocked->status)->toBe(RequestVerificationStatus::Cooldown)
        ->and($verification->fresh()->code_generation)->toBe(1);

    $verification->forceFill(['delivery_claimed_at' => now()->subSeconds(61)])->save();
    $recovered = requestTaskThreeCode($window, 'claimed@example.com', $first->publicId, $first->flowToken);

    expect($recovered->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($verification->fresh()->code_generation)->toBe(2)
        ->and($verification->fresh()->delivery_claim_token)->toBeNull()
        ->and($verification->fresh()->delivery_claimed_at)->toBeNull();
});

it('uses the job timeout safety boundary when configured claim ttl is too short', function () {
    config([
        'voting.delivery.claim_ttl_seconds' => 1,
        'voting.delivery.job_timeout_seconds' => 15,
        'voting.delivery.claim_safety_margin_seconds' => 1,
    ]);
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'effective-claim@example.com');
    $verification = VoteVerification::query()->where('public_id', $first->publicId)->sole();
    $verification->forceFill([
        'last_sent_at' => now()->subMinutes(2),
        'delivery_claim_token' => hash('sha256', 'effective-owner'),
        'delivery_claimed_at' => now(),
    ])->save();

    CarbonImmutable::setTestNow('2026-08-13 18:00:15 UTC');
    $blocked = requestTaskThreeCode($window, 'effective-claim@example.com', $first->publicId, $first->flowToken);

    expect($blocked->status)->toBe(RequestVerificationStatus::Cooldown)
        ->and($blocked->retryAfterSeconds)->toBe(1)
        ->and($verification->fresh()->code_generation)->toBe(1);

    CarbonImmutable::setTestNow('2026-08-13 18:00:16 UTC');
    $recovered = requestTaskThreeCode($window, 'effective-claim@example.com', $first->publicId, $first->flowToken);

    expect($recovered->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($verification->fresh()->code_generation)->toBe(2);
});

it('rate limits repeated requests by email without a network counter', function () {
    $window = requestWindow();

    foreach (range(1, 3) as $attempt) {
        expect(requestTaskThreeCode($window, 'limited@example.com')->status)
            ->toBe(RequestVerificationStatus::Accepted);
    }

    $emailLimited = requestTaskThreeCode(
        $window,
        'limited@example.com',
    );

    expect($emailLimited->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($emailLimited->publicId)->toBeNull()
        ->and($emailLimited->flowToken)->toBeNull();

    foreach (range(1, 7) as $attempt) {
        expect(requestTaskThreeCode($window, "shared-{$attempt}@example.com")->status)
            ->toBe(RequestVerificationStatus::Accepted);
    }

    expect(VoteVerification::query()->whereNull('ip_hash')->count())
        ->toBe(8);
});

it('returns neutral accepted results for initial email-only exhaustion and bounds denial telemetry', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 1, 'decay_minutes' => 15],
    ]);
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'activity-private@example.com');

    expect($first->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($first->publicId)->not->toBeNull();

    foreach (range(31, 35) as $suffix) {
        $neutral = requestTaskThreeCode(
            $window,
            'activity-private@example.com',
        );

        expect($neutral->status)->toBe(RequestVerificationStatus::Accepted)
            ->and($neutral->publicId)->toBeNull()
            ->and($neutral->flowToken)->toBeNull();
    }

    expect(VoteVerification::query()->count())->toBe(1)
        ->and(SecurityEvent::query()->where('event_type', SecurityEventType::RateLimited)->count())->toBe(1);
});

it('does not retain an IP-derived voting signal when requesting a code', function () {
    $window = requestWindow();
    $result = requestTaskThreeCode($window, 'network-free@example.com');
    $verification = VoteVerification::query()->where('public_id', $result->publicId)->sole();

    expect($result->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($verification->ip_hash)->toBeNull()
        ->and(SecurityEvent::query()
            ->where('voting_window_id', $window->id)
            ->whereNotNull('ip_hash')
            ->exists())
        ->toBeFalse();
});

it('allows distinct voters without a shared-network restriction', function () {
    config([
        'voting.rate_limits.request_email' => ['max_attempts' => 20, 'decay_minutes' => 15],
    ]);
    $window = requestWindow();
    requestTaskThreeCode($window, 'ip-first@example.com');
    $secondVoter = requestTaskThreeCode($window, 'ip-second@example.com');

    expect($secondVoter->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($secondVoter->publicId)->not->toBeNull()
        ->and(VoteVerification::query()->count())->toBe(2);
});

it('does not invoke voting honeypot or form-age controls for a valid email request', function () {
    app()->instance(BotChallenge::class, new class implements BotChallenge
    {
        public function issue(string $sessionBinding): string
        {
            return 'unused';
        }

        public function passes(string $token, string $sessionBinding, string $honeypot): bool
        {
            throw new RuntimeException('Voting must not consult bot controls.');
        }
    });

    $result = requestTaskThreeCode(requestWindow(), 'without-heuristics@example.com');

    expect($result->status)->toBe(RequestVerificationStatus::Accepted);
});

it('returns the same neutral request result even when the email already voted', function () {
    $window = requestWindow();
    $first = requestTaskThreeCode($window, 'already@example.com');
    $verification = VoteVerification::query()->where('public_id', $first->publicId)->sole();
    $verification->update(['verified_at' => now()]);
    Vote::query()->create([
        'voting_window_id' => $window->id,
        'project_id' => taskThreeProjectId(),
        'voter_identity_hash' => $verification->email_hash,
        'verification_id' => $verification->id,
    ]);

    $second = requestTaskThreeCode($window, 'already@example.com');

    expect($second->status)->toBe(RequestVerificationStatus::Accepted)
        ->and($second->publicId)->toBeNull()
        ->and($second->flowToken)->toBeNull()
        ->and(VoteVerification::query()->count())->toBe(1);
});

it('does not cross exact voting windows when resending an opaque flow', function () {
    $firstWindow = requestWindow('request-window-a');
    $otherWindow = requestWindow('request-window-b');
    $flow = requestTaskThreeCode($firstWindow, 'window@example.com');

    $result = requestTaskThreeCode(
        $otherWindow,
        'window@example.com',
        $flow->publicId,
        $flow->flowToken,
    );

    expect($result->status)->toBe(RequestVerificationStatus::SessionExpired);
});

it('returns a typed invalid-email result without writing or sending', function () {
    $window = requestWindow();

    $result = requestTaskThreeCode($window, 'not-an-email');

    expect($result->status)->toBe(RequestVerificationStatus::InvalidEmail)
        ->and($result->publicId)->toBeNull()
        ->and(VoteVerification::query()->count())->toBe(0);
});

function requestTaskThreeCode(
    VotingWindow $window,
    string $email,
    ?string $publicId = null,
    ?string $flowToken = null,
) {
    return app(RequestVerificationCode::class)->execute(
        $window,
        $email,
        $publicId,
        $flowToken,
    );
}

function requestEmailRateAttempts(string $normalizedEmail): int
{
    $emailSignal = app(VoterIdentityHasher::class)->hash($normalizedEmail);
    $key = 'voting:request:email:'.app(NetworkSignalHasher::class)->forEmailPurpose('request', $emailSignal);

    return (int) app(CacheRateLimiter::class)->attempts($key);
}

final class RequestVerificationDeliverySpy implements VerificationCodeSender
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

    public function count(): int
    {
        return count($this->deliveries);
    }

    public function probeCount(): int
    {
        return $this->probes;
    }
}

final class RequestVerificationThrowingSender implements VerificationCodeSender
{
    public ?VerificationDelivery $delivery = null;

    public int $sendCount = 0;

    public int $probeCount = 0;

    public function __construct(private readonly ?Closure $beforeThrow = null) {}

    public function send(VerificationDelivery $delivery): void
    {
        $this->sendCount++;
        $this->delivery = $delivery;

        if ($this->beforeThrow instanceof Closure) {
            ($this->beforeThrow)($delivery);
        }

        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }

    public function probeDispatch(): void
    {
        $this->probeCount++;

        throw new VerificationDeliveryException('Verification delivery is unavailable.');
    }
}

function requestWindow(string $event = 'request-window'): VotingWindow
{
    return VotingWindow::query()->create([
        'event_key' => $event,
        'opens_at' => CarbonImmutable::parse('2026-08-13 17:00:00 UTC'),
        'closes_at' => CarbonImmutable::parse('2026-08-13 20:00:00 UTC'),
        'timezone' => 'Atlantic/Canary',
    ]);
}

function taskThreeProjectId(): int
{
    return DB::table('projects')->insertGetId([
        'slug' => 'task-three-project',
        'team_name' => 'Team',
        'project_name' => 'Project',
        'island' => 'Tenerife',
        'summary' => 'Summary',
        'description' => 'Description',
        'display_order' => 1,
        'media_state' => 'none',
        'is_fictitious' => true,
        'is_published' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}
