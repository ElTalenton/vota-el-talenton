<?php

namespace App\Voting\Antibot;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class SessionFormChallenge implements BotChallenge
{
    public function issue(string $sessionBinding): string
    {
        $issuedAt = CarbonImmutable::now('UTC')->getTimestamp();
        $nonce = Str::random(32);
        $payload = $issuedAt.'.'.$nonce;
        $signature = hash_hmac('sha256', $payload."\0".$sessionBinding, $this->key());

        return rtrim(strtr(base64_encode($payload.'.'.$signature), '+/', '-_'), '=');
    }

    public function passes(string $token, string $sessionBinding, string $honeypot): bool
    {
        if ($honeypot !== '') {
            return $this->reject('honeypot_filled');
        }

        if ($token === '' || $sessionBinding === '') {
            return $this->reject('missing_token_or_session');
        }

        try {
            $decoded = base64_decode(strtr($token, '-_', '+/'), true);

            if (! is_string($decoded)) {
                return $this->reject('undecodable_token');
            }

            [$issuedAt, $nonce, $signature] = explode('.', $decoded, 3) + [null, null, null];

            if (! ctype_digit((string) $issuedAt) || ! is_string($nonce) || strlen($nonce) !== 32 || ! is_string($signature)) {
                return $this->reject('malformed_token');
            }

            $payload = $issuedAt.'.'.$nonce;
            $expected = hash_hmac('sha256', $payload."\0".$sessionBinding, $this->key());

            if (! hash_equals($expected, $signature)) {
                return $this->reject('signature_mismatch');
            }

            $age = CarbonImmutable::now('UTC')->getTimestamp() - (int) $issuedAt;
            $minimum = (int) config('voting.antibot.min_age_seconds', 3);
            $maximum = (int) config('voting.antibot.max_age_minutes', 30) * 60;

            if ($age < $minimum) {
                return $this->reject('token_too_new');
            }

            if ($age > $maximum) {
                return $this->reject('token_expired');
            }

            return true;
        } catch (Throwable) {
            return $this->reject('exception');
        }
    }

    /**
     * Logged without any submitted field values (name/email/phone) so this
     * carries no PII — only the reason, useful for telling a real bot apart
     * from a false positive (e.g. an autofill tool filling the honeypot)
     * without having to reproduce the submission by hand.
     */
    private function reject(string $reason): false
    {
        Log::info('registration.antibot_rejected', ['reason' => $reason]);

        return false;
    }

    private function key(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return is_string($decoded) ? $decoded : '';
        }

        return $key;
    }
}
