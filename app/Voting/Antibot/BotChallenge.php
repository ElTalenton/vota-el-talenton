<?php

namespace App\Voting\Antibot;

interface BotChallenge
{
    public function issue(string $sessionBinding): string;

    public function passes(
        string $token,
        string $sessionBinding,
        string $honeypot,
    ): bool;
}
