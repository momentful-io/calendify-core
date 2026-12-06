<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Json\StrictJson;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/** Closed scalar query grammar shared by native and API adapters. */
final class CatalogueQueryInput
{
    private const array FIELDS = [
        'q',
        'kind',
        'sort',
        'locale',
        'limit',
        'cursor',
        'type',
        'category',
        'location',
        'date',
        'dateFrom',
        'dateThrough',
        'dateBefore',
        'dateMode',
        'timezone',
        'schedules',
        'country',
        'postalCode',
        'attributes',
        'seed',
        'personal',
        'similarTo',
        'timeState',
        'featured',
        'publisher',
        'context',
        'owner',
        'mainCollection',
        'page',
    ];

    /** The canonical resource path fixes the family; clients cannot override it through kind. */
    public static function resource(Request $request, string $kind): CatalogueQuery
    {
        if ($request->query->has('kind')) {
            throw new InvalidInput('request.invalid');
        }

        return self::from($request, kind: $kind);
    }

    public static function from(
        Request $request,
        string $locale = 'en',
        string $kind = 'all',
        string $sort = 'relevance',
        bool $presentation = false,
    ): CatalogueQuery {
        $allowed = self::FIELDS;
        if ($presentation) {
            $allowed[] = 'view';
        }
        $query = self::query($request, $allowed);
        if ($presentation) {
            $query = self::presentationFilters($query);
        }
        if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '20')
            || (isset($query['view']) && !\in_array($query['view'], ['list', 'grid'], true))) {
            throw new InvalidInput('request.invalid');
        }

        return new CatalogueQuery(
            $query['q'] ?? '',
            $query['kind'] ?? $kind,
            $query['sort'] ?? $sort,
            $query['locale'] ?? $locale,
            (int) ($query['limit'] ?? 20),
            $query['cursor'] ?? null,
            $query['type'] ?? null,
            self::identity($query, 'category'),
            self::identity($query, 'location'),
            self::dates($query),
            self::schedules($query),
            isset($query['country']) ? new CountryCode(strtoupper($query['country'])) : null,
            $query['postalCode'] ?? null,
            self::attributes($query),
            $query['seed'] ?? null,
            $query['timezone'] ?? null,
            $query['personal'] ?? null,
            self::identity($query, 'similarTo'),
            $query['timeState'] ?? null,
            self::featured($query),
            self::identity($query, 'publisher'),
            self::identity($query, 'context'),
            self::identity($query, 'owner'),
            self::identity($query, 'mainCollection'),
            self::page($query),
        );
    }

    /** @param list<string> $allowed
     * @return array<string,string>
     */
    public static function query(Request $request, array $allowed): array
    {
        $raw = $request->server->get('QUERY_STRING', '');
        if (!\is_string($raw) || \strlen($raw) > 8192 || '' !== $request->getContent()) {
            throw new InvalidInput('request.invalid');
        }
        $keys = array_map(static fn(string $part): string => urldecode(explode('=', $part, 2)[0]),
            '' === $raw ? [] : explode('&', $raw));
        if ([] !== array_diff($keys, $allowed) || \count($keys) !== \count(array_unique($keys))) {
            throw new InvalidInput('request.invalid');
        }
        $query = $request->query->all();
        if ([] !== array_diff(array_keys($query), $allowed)
            || !array_all(
                $query,
                static fn(mixed $value): bool => \is_string($value),
            )) {
            throw new InvalidInput('request.invalid');
        }

        return $query;
    }

    /** @param array<string,string> $query
     * @return array<string,string>
     */
    private static function presentationFilters(array $query): array
    {
        $query = self::presentationDates($query);
        if ('random' === ($query['sort'] ?? null) && !isset($query['seed'])) {
            $query['seed'] = bin2hex(random_bytes(16));
        }
        foreach (['country', 'postalCode'] as $optional) {
            if ('' === ($query[$optional] ?? null)) {
                unset($query[$optional]);
            }
        }

        return $query;
    }

    /** Optional native form fields are presentation conveniences, never API defaults.
     * @param array<string,string> $query
     *
     * @return array<string,string>
     */
    private static function presentationDates(array $query): array
    {
        if (!isset($query['date']) && isset($query['dateFrom'], $query['dateThrough'])) {
            if ('' === $query['dateFrom'] && '' === $query['dateThrough']) {
                unset($query['dateFrom'], $query['dateThrough']);
                if (!isset($query['dateBefore'])) {
                    unset($query['dateMode']);
                    if ('date' !== ($query['sort'] ?? null) && !isset($query['timeState'])) {
                        unset($query['timezone']);
                    }
                }
            } elseif ('' === $query['dateThrough']) {
                $query['dateThrough'] = $query['dateFrom'];
            }
        }

        return $query;
    }

    /** @param array<string,string> $query */
    private static function identity(array $query, string $key): ?Identity
    {
        return isset($query[$key]) ? Identity::fromString($query[$key]) : null;
    }

    /** @param array<string,string> $query */
    private static function dates(array $query): ?CatalogueDateFilter
    {
        if (('date' === ($query['sort'] ?? null) || isset($query['timeState']))
            && !array_any(
                ['date', 'dateFrom', 'dateThrough', 'dateBefore', 'dateMode'],
                static fn(string $key): bool => isset($query[$key]),
            )) {
            return null;
        }
        if (!array_any(['date', 'dateFrom', 'dateThrough', 'dateBefore', 'dateMode', 'timezone'],
            static fn(string $key): bool => isset($query[$key]))) {
            return null;
        }
        $day = isset($query['date']);
        if ($day
            && array_any(['dateFrom', 'dateThrough', 'dateBefore'],
                static fn(string $key): bool => isset($query[$key]))) {
            throw new InvalidInput('catalogue.invalid_dates');
        }

        return new CatalogueDateFilter(
            $query['date'] ?? $query['dateFrom'] ?? null, $query['date'] ?? $query['dateThrough'] ?? null,
            $query['timezone'] ?? 'UTC', $query['dateMode'] ?? 'overlap', $query['dateBefore'] ?? null,
        );
    }

    /** @param array<string,string> $query
     * @return list<Identity>|null
     */
    private static function schedules(array $query): ?array
    {
        if (!isset($query['schedules'])) {
            return null;
        }
        $values = explode(',', $query['schedules']);
        if (\count($values) > 100) {
            throw new InvalidInput('catalogue.invalid_schedule_scope');
        }

        return array_map(Identity::fromString(...), $values);
    }

    /** @param array<string,string> $query
     * @return array<string,mixed>|null
     */
    private static function attributes(array $query): ?array
    {
        if (!isset($query['attributes'])) {
            return null;
        }
        $value = (new StrictJson(maxBytes: 4096, maxDepth: 4))->decode($query['attributes']);
        if (!$value instanceof stdClass) {
            throw new InvalidInput('catalogue.invalid_attributes');
        }

        return get_object_vars($value);
    }

    /** @param array<string,string> $query */
    private static function featured(array $query): bool
    {
        return match ($query['featured'] ?? '0') {
            '0' => false,
            '1' => true,
            default => throw new InvalidInput('request.invalid'),
        };
    }

    /** Parse mutually exclusive numbered/cursor navigation without applying a count cap.
     * @param array<string,string> $query
     */
    public static function page(array $query): ?int
    {
        if (!isset($query['page'])) {
            return null;
        }
        if (!preg_match('/\A[1-9][0-9]{0,6}\z/', $query['page']) || (int) $query['page'] > CatalogueQuery::MAX_PAGE
            || isset($query['cursor'])) {
            throw new InvalidInput('catalogue.invalid_page');
        }

        return (int) $query['page'];
    }

    /** @return array{CatalogueQuery,OccurrenceQuery} */
    public static function occurrences(Request $request, ?OccurrenceQuery $defaults = null): array
    {
        [$selection, $window] = self::occurrenceRequests($request);

        return [self::from($selection, $defaults->locale ?? 'en'), OccurrenceQueryInput::from($window, $defaults)];
    }

    /** Validate original syntax before splitting the two existing grammars; dates never shadow each other.
     * @return array{Request,Request} Identity selection and occurrence window/display requests
     */
    public static function occurrenceRequests(Request $request, bool $presentation = false): array
    {
        $identityFields = array_values(array_diff(self::FIELDS, ['limit', 'cursor', 'page']));
        $windowFields = [
            'windowFrom',
            'windowUntil',
            'timezone',
            'locale',
            'pageSize',
            'after',
            'eventQuery',
            'eventSort',
            'eventDateMode',
            'track',
            'format',
            'room',
            'language',
            'eventCategory',
            'eventLocation',
            'favorites',
            'filterOptions',
            'temporal',
            'dayCounts',
            'representation',
        ];
        if ($presentation) {
            $windowFields = [...$windowFields, 'view', 'calendarDate'];
        }
        QuerySyntax::validate($request, array_values(array_unique([...$identityFields, ...$windowFields])));
        $raw = $request->query->all();
        $identity = array_intersect_key($raw, array_flip($identityFields));
        if ('date' !== ($identity['sort'] ?? null) && !isset($identity['timeState'])
            && [] === array_intersect(
                ['date', 'dateFrom', 'dateThrough', 'dateBefore', 'dateMode'],
                array_keys($identity),
            )) {
            unset($identity['timezone']);
        }
        $window = [];
        foreach (array_intersect_key($raw, array_flip($windowFields)) as $key => $value) {
            $key = [
                'windowFrom' => 'dateFrom',
                'windowUntil' => 'dateUntil',
                'calendarDate' => 'date',
                'eventCategory' => 'category',
                'eventLocation' => 'location',
                'eventQuery' => 'q',
                'eventSort' => 'sort',
                'eventDateMode' => 'dateMode',
            ][$key] ?? $key;
            $window[$key] = $value;
        }

        return [self::queryRequest($request, $identity), self::queryRequest($request, $window)];
    }

    /** @param array<string,mixed> $values Already checked original keys/duplicates/body */
    private static function queryRequest(Request $request, array $values): Request
    {
        $part = clone $request;
        $part->query = clone $request->query;
        $part->query->replace($values);
        $part->server = clone $request->server;
        $part->server->set('QUERY_STRING', http_build_query($values));

        return $part;
    }
}
