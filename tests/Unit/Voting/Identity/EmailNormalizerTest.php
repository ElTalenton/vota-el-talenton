<?php

use App\Voting\Identity\EmailNormalizer;
use App\Voting\Identity\VoterIdentityHasher;

it('normalizes unicode email casing and an internationalized domain', function () {
    $normalized = (new EmailNormalizer)->normalize('  ÜSER.Name+Promo@MÜNICH.Example  ');

    expect($normalized)->toBe('üser.name+promo@xn--mnich-kva.example');
});

it('normalizes composed and decomposed unicode to the same identity', function () {
    $normalizer = new EmailNormalizer;

    expect($normalizer->normalize("CAFE\u{0301}@example.com"))
        ->toBe('café@example.com')
        ->toBe($normalizer->normalize('CAFÉ@example.com'));
});

it('uses full unicode case folding for equivalent local parts', function () {
    $normalizer = new EmailNormalizer;

    expect($normalizer->normalize('Straße@EXAMPLE.COM'))
        ->toBe('strasse@example.com')
        ->toBe($normalizer->normalize('STRASSE@example.com'));
});

it('derives the same voter identity hmac after full unicode case folding', function () {
    $normalizer = new EmailNormalizer;
    $hasher = new VoterIdentityHasher(key: 'test-voting-key');

    expect($hasher->hash($normalizer->normalize('Straße@EXAMPLE.COM')))
        ->toBe($hasher->hash($normalizer->normalize('STRASSE@example.com')));
});

it('returns the same ascii domain for unicode and punycode labels', function () {
    $normalizer = new EmailNormalizer;

    expect($normalizer->normalize('voter@münich.example'))
        ->toBe('voter@xn--mnich-kva.example')
        ->toBe($normalizer->normalize('voter@xn--mnich-kva.example'));
});

it('applies unicode lowercase without locale-sensitive Turkish rules', function () {
    expect((new EmailNormalizer)->normalize('İREM@EXAMPLE.COM'))
        ->toBe("i\u{0307}rem@example.com");
});

it('preserves dots plus aliases and uses the final at sign', function () {
    $normalized = (new EmailNormalizer)->normalize('"Sales.Team+Promo@Canarias"@Example.COM');

    expect($normalized)->toBe('"sales.team+promo@canarias"@example.com');
});

it('rejects malformed email addresses', function (string $email) {
    expect(fn () => (new EmailNormalizer)->normalize($email))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'missing domain' => 'voter@',
    'missing local part' => '@example.com',
    'multiple unquoted at signs' => 'voter@@example.com',
    'not an email' => 'not-an-email',
    'invalid unicode domain' => "voter@\u{DC00}.example",
    'quoted control character' => '"bad'."\n".'value"@example.com',
    'local part longer than 64 octets' => str_repeat('a', 65).'@example.com',
    'local part longer than 64 octets after case folding' => str_repeat('İ', 32).'@example.com',
    'address longer than 254 octets' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61).'.com',
]);
