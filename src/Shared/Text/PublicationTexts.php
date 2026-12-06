<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Text;

use Calendify\Core\Api\Exception\InvalidInput;

/** Shared field-wise locale fallback; explicit empty survives and null falls through. */
final class PublicationTexts
{
    /** Validated native title query, shared by dated and undated collection selection. */
    public static function searchText(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text, 'UTF-8') > 200
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            throw new InvalidInput('reader.invalid_request');
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Safe literal native prefixes. The SQL engine alone decides whether a term is indexed. */
    public static function nativeQuery(string $text): string
    {
        preg_match_all('/[\p{L}\p{N}_][\p{L}\p{N}\p{M}_]*/u', $text, $words);

        $terms = array_values(array_unique($words[0]));
        $required = \count($terms) > 1 ? '+' : '';

        return implode(' ', array_map(static fn(string $word): string => $required . $word . '*', $terms));
    }

    /**
     * @param array<string, array<string, mixed>> $texts
     * @param array<string, array<string, string|null>|null> $overrides
     *
     * @return array{array{title: ?string, summary: ?string, body: ?string}, array<string, string>}
     */
    public function select(array $texts, string $requested, string $default, array $overrides = []): array
    {
        foreach ($overrides as $locale => $fields) {
            if (null === $fields) {
                unset($texts[$locale]);
            } else {
                $texts[$locale] = array_replace($texts[$locale] ?? [], $fields);
            }
        }
        $selected = ['title' => null, 'summary' => null, 'body' => null];
        $locales = [];
        foreach (array_keys($selected) as $field) {
            foreach ($this->chain($requested, $default) as $language) {
                if (isset($texts[$language][$field])) {
                    $selected[$field] = (string) $texts[$language][$field];
                    $locales[$field] = $language;
                    break;
                }
            }
        }

        return [$selected, $locales];
    }

    /** @return list<string> */
    public function chain(string $requested, string $default): array
    {
        return array_values(
            array_unique([strtolower($requested), strtolower(explode('-', $requested)[0]), strtolower($default)]),
        );
    }
}
