<?php

namespace App\Voting\Verification;

final class VerificationMailerPolicy
{
    private const ALLOWED_QUEUE_DRIVERS = [
        'beanstalkd',
        'database',
        'redis',
        'sqs',
    ];

    private const ALLOWED_TRANSPORTS = [
        'smtp',
        'ses',
        'ses-v2',
        'postmark',
        'resend',
        'mailgun',
    ];

    public function __construct(private readonly VerificationDeliveryClaim $deliveryClaim) {}

    public function assertSafe(): string
    {
        if (! app()->environment('production')) {
            throw $this->unavailable();
        }

        $mailer = config('voting.delivery.mailer');

        if ($mailer !== 'verification') {
            throw $this->unavailable();
        }

        if (! empty(config('mail.driver'))) {
            throw $this->unavailable();
        }

        $queue = config('queue.default');

        if (! is_string($queue) || $queue === '') {
            throw $this->unavailable();
        }

        $this->assertQueueTreeIsSafe($queue, []);
        $this->assertMailerTreeIsSafe($mailer, []);

        return $mailer;
    }

    /** @param array<string, true> $ancestors */
    private function assertMailerTreeIsSafe(string $name, array $ancestors): void
    {
        if (isset($ancestors[$name])) {
            throw $this->unavailable();
        }

        $configuration = config('mail.mailers.'.$name);

        if (! is_array($configuration)) {
            throw $this->unavailable();
        }

        if (isset($configuration['url'])) {
            throw $this->unavailable();
        }

        $transport = $configuration['transport'] ?? null;

        if (! is_string($transport) || $transport === '') {
            throw $this->unavailable();
        }

        if (in_array($transport, self::ALLOWED_TRANSPORTS, true)) {
            $timeout = $configuration['timeout'] ?? null;

            if (! is_numeric($timeout) || (float) $timeout <= 0 || (float) $timeout > $this->deliveryClaim->jobTimeoutSeconds()) {
                throw $this->unavailable();
            }

            return;
        }

        if (! in_array($transport, ['failover', 'roundrobin'], true)) {
            throw $this->unavailable();
        }

        $children = $configuration['mailers'] ?? null;

        if (! is_array($children) || $children === []) {
            throw $this->unavailable();
        }

        $ancestors[$name] = true;

        foreach ($children as $child) {
            if (! is_string($child) || $child === '') {
                throw $this->unavailable();
            }

            $this->assertMailerTreeIsSafe($child, $ancestors);
        }
    }

    /** @param array<string, true> $ancestors */
    private function assertQueueTreeIsSafe(string $name, array $ancestors): void
    {
        if (isset($ancestors[$name])) {
            throw $this->unavailable();
        }

        $configuration = config('queue.connections.'.$name);

        if (! is_array($configuration)) {
            throw $this->unavailable();
        }

        $driver = $configuration['driver'] ?? null;

        if (in_array($driver, self::ALLOWED_QUEUE_DRIVERS, true)) {
            return;
        }

        if ($driver !== 'failover') {
            throw $this->unavailable();
        }

        $children = $configuration['connections'] ?? null;

        if (! is_array($children) || $children === []) {
            throw $this->unavailable();
        }

        $ancestors[$name] = true;

        foreach ($children as $child) {
            if (! is_string($child) || $child === '') {
                throw $this->unavailable();
            }

            $this->assertQueueTreeIsSafe($child, $ancestors);
        }
    }

    private function unavailable(): VerificationDeliveryException
    {
        return new VerificationDeliveryException('Verification delivery is unavailable.');
    }
}
