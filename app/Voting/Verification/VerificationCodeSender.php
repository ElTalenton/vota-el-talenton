<?php

namespace App\Voting\Verification;

interface VerificationCodeSender
{
    public function send(VerificationDelivery $delivery): void;

    public function probeDispatch(): void;
}
