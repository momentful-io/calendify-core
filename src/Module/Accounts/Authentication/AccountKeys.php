<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\InvalidInput;
use Composer\InstalledVersions;
use Normalizer;
use SensitiveParameter;
use Symfony\Polyfill\Mbstring\Mbstring;

/** Login uniqueness policy; display strings are retained separately, never truncated. */
final class AccountKeys
{
    public function username(string $display): string
    {
        $key = Mbstring::mb_convert_case(
            $this->normalize($display, Normalizer::FORM_KC),
            Mbstring::MB_CASE_FOLD,
            'UTF-8',
        );
        if (mb_strlen($key, 'UTF-8') > 512) {
            throw new InvalidInput('account.username_unrepresentable');
        }

        return $key;
    }

    private function normalize(#[SensitiveParameter] string $value, int $form): string
    {
        if ('' === $value || !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidInput('account.invalid_identifier');
        }
        $normalized = Normalizer::normalize($value, $form);
        if (false === $normalized) {
            throw new InvalidInput('account.invalid_identifier');
        }

        return $normalized;
    }

    public function email(#[SensitiveParameter] string $display): string
    {
        $separator = strrpos($display, '@');
        if (false === $separator || 0 === $separator || $separator === \strlen($display) - 1) {
            throw new InvalidInput('account.invalid_email');
        }
        $local = Mbstring::mb_convert_case(
            $this->normalize(substr($display, 0, $separator), Normalizer::FORM_C),
            Mbstring::MB_CASE_FOLD,
            'UTF-8',
        );
        $domain = idn_to_ascii(
            substr($display, $separator + 1),
            \IDNA_USE_STD3_RULES | \IDNA_NONTRANSITIONAL_TO_ASCII,
            \INTL_IDNA_VARIANT_UTS46,
            $info,
        );
        if (false === $domain || 0 !== $info['errors']) {
            throw new InvalidInput('account.invalid_email_domain');
        }
        $key = $local . '@' . strtolower($domain);
        if (mb_strlen($key, 'UTF-8') > 254) {
            throw new InvalidInput('account.email_unrepresentable');
        }

        return $key;
    }

    /** Store at installation; a change requires collision preflight, not automatic rewriting. */
    public function policyIdentifier(): string
    {
        return 'calendify-account-keys/1;icu=' . \INTL_ICU_VERSION . ';fold=' . InstalledVersions::getVersion(
            'symfony/polyfill-mbstring',
        );
    }
}
