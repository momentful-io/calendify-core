<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Symfony\Component\HttpFoundation\Request;

/** Closed query syntax, duplicate/filter-array shape and body admission for trusted HTTP grammars. */
final class QuerySyntax
{
    /** Closed original request syntax shared by HTTP adapters; no domain selection or defaults.
     * Values remain validated by the ordinary parsers after partitioning; no request-supplied field allowance.
     *
     * @param list<string> $allowed Trusted adapter grammar
     */
    public static function validate(Request $request, array $allowed, bool $allowBody = false): void
    {
        $raw = $request->server->get('QUERY_STRING', '');
        if (!\is_string($raw) || \strlen($raw) > 8192 || (!$allowBody && '' !== $request->getContent())) {
            throw new InvalidInput('reader.invalid_request');
        }
        self::unique($raw);
        $query = $request->query->all();
        if ([] !== array_diff(array_keys($query), $allowed)) {
            throw new InvalidInput('reader.unsupported_query');
        }
    }

    private static function unique(string $raw): void
    {
        if ('' === $raw) {
            return;
        }
        $seen = [];
        $styles = [];
        foreach (explode('&', $raw) as $part) {
            $name = urldecode(explode('=', $part, 2)[0]);
            if (self::repeatableFilter($name, $styles)) {
                continue;
            }
            if ('' === $name || isset($seen[$name])) {
                throw new InvalidInput('reader.invalid_request');
            }
            $seen[$name] = true;
        }
    }

    /** @param array<string,string> $styles */
    private static function repeatableFilter(string $name, array &$styles): bool
    {
        if (!preg_match(
            '/\A(track|format|room|language|category|location|eventCategory|eventLocation)(\[(?:[0-9]+)?\])?\z/',
            $name,
            $match,
        )) {
            return false;
        }
        $style = match ($match[2] ?? '') {
            '' => 'scalar',
            '[]' => 'append',
            default => 'indexed',
        };
        if (isset($styles[$match[1]]) && $styles[$match[1]] !== $style) {
            throw new InvalidInput('reader.invalid_filter');
        }
        $styles[$match[1]] = $style;

        return 'append' === $style;
    }

    /** @return list<string> */
    public static function filterValues(mixed $value): array
    {
        $values = \is_string($value) ? [$value] : $value;
        if (!\is_array($values) || !array_is_list($values)
            || array_any(
                $values,
                static fn(mixed $item): bool => !\is_string($item),
            )) {
            throw new InvalidInput('reader.invalid_filter');
        }

        return $values;
    }
}
