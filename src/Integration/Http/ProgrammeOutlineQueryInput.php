<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutlineQuery;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Symfony\Component\HttpFoundation\Request;

/** Undated programme-outline transport grammar; authorization and selection remain in Core operations. */
final class ProgrammeOutlineQueryInput
{
    /** Undated outline grammar; trusted adapters may add their own scalar presentation fields.
     * @param list<string> $adapterFields
     */
    public static function from(
        Request $request,
        array $adapterFields = [],
        bool $defaultOptions = false,
    ): ProgrammeOutlineQuery {
        QuerySyntax::validate(
            $request,
            array_merge(
                ['locale', 'limit', 'cursor', 'category', 'location', 'q', 'sort', 'filterOptions', 'representation'],
                $adapterFields,
            ),
        );
        $query = $sets = [];
        foreach ($request->query->all() as $key => $value) {
            if (\in_array($key, ['category', 'location'], true)) {
                $sets[$key] = QuerySyntax::filterValues($value);
            } else {
                if (!\is_string($value)) {
                    throw new InvalidInput('reader.invalid_request');
                }
                $query[$key] = $value;
            }
        }
        if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '25')
            || !\in_array(
                $query['filterOptions'] ?? '0',
                ['0', '1'],
                true,
            )) {
            throw new InvalidInput('programme.invalid_query');
        }

        return new ProgrammeOutlineQuery(
            $query['locale'] ?? 'en',
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            $sets['category'] ?? [],
            $sets['location'] ?? [],
            $query['q'] ?? '',
            $query['sort'] ?? 'date',
            isset($query['filterOptions']) ? '1' === $query['filterOptions'] : $defaultOptions,
            PublicationReadShape::tryFrom($query['representation'] ?? 'full') ?? throw new InvalidInput(
                'reader.invalid_request',
            ),
        );
    }
}
