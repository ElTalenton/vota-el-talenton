<?php

use App\Voting\Verification\VerificationCodeGenerator;

it('generates six cryptographic digits including leading zeroes', function () {
    $codes = array_map(
        fn (): string => (new VerificationCodeGenerator)->generate(),
        range(1, 200),
    );

    expect($codes)
        ->each->toMatch('/^[0-9]{6}$/')
        ->and(count(array_unique($codes)))->toBeGreaterThan(190);
});
