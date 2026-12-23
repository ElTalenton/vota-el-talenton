<?php

namespace App\Voting\Identity;

use InvalidArgumentException;
use LogicException;
use Normalizer;

final class EmailNormalizer
{
    public function normalize(string $email): string
    {
        $this->ensureUnicodeSupport();

        $email = trim($email);
        $separator = strrpos($email, '@');

        if ($separator === false) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        $localPart = Normalizer::normalize(substr($email, 0, $separator), Normalizer::FORM_C);
        $domain = Normalizer::normalize(substr($email, $separator + 1), Normalizer::FORM_C);

        if (! is_string($localPart) || ! is_string($domain) || $localPart === '' || $domain === '') {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        $domain = mb_strtolower($domain, 'UTF-8');
        $idnInfo = [];
        $asciiDomain = idn_to_ascii(
            $domain,
            IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES,
            INTL_IDNA_VARIANT_UTS46,
            $idnInfo,
        );

        if ($asciiDomain === false || ($idnInfo['errors'] ?? 0) !== 0) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        $asciiDomain = strtolower($asciiDomain);
        $validatable = $localPart.'@'.$asciiDomain;

        if (
            strlen($localPart) > 64
            || strlen($validatable) > 254
            || filter_var($validatable, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false
        ) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        $normalizedLocalPart = Normalizer::normalize(
            mb_convert_case($localPart, MB_CASE_FOLD, 'UTF-8'),
            Normalizer::FORM_C,
        );

        if (! is_string($normalizedLocalPart)) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        $normalized = $normalizedLocalPart.'@'.$asciiDomain;

        if (strlen($normalizedLocalPart) > 64 || strlen($normalized) > 254) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        return $normalized;
    }

    private function ensureUnicodeSupport(): void
    {
        if (
            ! class_exists(Normalizer::class)
            || ! function_exists('mb_strtolower')
            || ! function_exists('mb_convert_case')
            || ! function_exists('idn_to_ascii')
            || ! defined('MB_CASE_FOLD')
            || ! defined('IDNA_NONTRANSITIONAL_TO_ASCII')
            || ! defined('IDNA_USE_STD3_RULES')
            || ! defined('INTL_IDNA_VARIANT_UTS46')
        ) {
            throw new LogicException('Voting email normalization requires intl, IDNA UTS #46, and mbstring support.');
        }
    }
}
