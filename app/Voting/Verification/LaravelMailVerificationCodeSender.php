<?php

namespace App\Voting\Verification;

use Closure;
use Illuminate\Contracts\Encryption\Encrypter;
use Psr\Container\ContainerInterface;
use Throwable;

final readonly class LaravelMailVerificationCodeSender implements VerificationCodeSender
{
    public function __construct(
        private VerificationMailerPolicy $policy,
        private ContainerInterface $container,
    ) {}

    public function send(VerificationDelivery $delivery): void
    {
        $this->dispatchSafely(function () use ($delivery): void {
            SendVoteVerificationEmail::dispatch(
                $delivery->publicId,
                $delivery->generation,
                $delivery->normalizedEmail,
                $delivery->code,
            );
        });
    }

    public function probeDispatch(): void
    {
        $this->dispatchSafely(function (): void {
            ProbeVoteVerificationDelivery::dispatch();
        });
    }

    private function dispatchSafely(Closure $dispatch): void
    {
        $this->policy->assertSafe();

        try {
            if (! $this->container->get('encrypter') instanceof Encrypter) {
                throw new VerificationDeliveryException('Verification delivery is unavailable.');
            }

            $dispatch();
        } catch (Throwable) {
            throw new VerificationDeliveryException('Verification delivery is unavailable.');
        }
    }
}
