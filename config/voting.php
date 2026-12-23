<?php

return [
    'identity_key' => env('VOTING_IDENTITY_KEY'),

    'window' => [
        'event_key' => 'talenton-2026',
        'timezone' => 'Atlantic/Canary',
    ],

    'verification' => [
        'ttl_minutes' => 10,
        'resend_cooldown_seconds' => 60,
        'max_attempts' => 5,
    ],

    'delivery' => [
        'mailer' => env('VOTING_VERIFICATION_MAILER', 'verification'),
        'queue' => 'verification-mail',
        'job_timeout_seconds' => 15,
        'claim_ttl_seconds' => 60,
        'claim_safety_margin_seconds' => 1,
    ],

    'retention' => [
        'expired_pending_grace_hours' => 24,
        'consumed_tombstone_days' => 7,
        'failed_event_days' => 7,
        'security_event_days' => 30,
        'chunk_size' => 100,
    ],

    'rate_limits' => [
        'request_email' => ['max_attempts' => 6, 'decay_minutes' => 15],
        'verify_email' => ['max_attempts' => 10, 'decay_minutes' => 15],
    ],
];
