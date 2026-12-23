<?php

return [
    'identity_key' => env('REGISTRATION_IDENTITY_KEY'),

    'event' => [
        'key' => 'talenton-2026-final',
    ],

    // Honeypot/timing checks are handled by the shared App\Voting\Antibot\BotChallenge
    // binding, which reads its thresholds from voting.antibot.*.

    'rate_limits' => [
        'submit_email' => ['max_attempts' => 3, 'decay_minutes' => 15],
        'submit_ip' => ['max_attempts' => 10, 'decay_minutes' => 15],
    ],
];
