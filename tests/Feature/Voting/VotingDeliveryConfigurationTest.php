<?php

it('ships a per-email request budget that permits a code and five legitimate resend attempts', function () {
    /** @var array<string, mixed> $voting */
    $voting = require base_path('config/voting.php');

    expect($voting['rate_limits']['request_email'])->toBe([
        'max_attempts' => 6,
        'decay_minutes' => 15,
    ]);
});
