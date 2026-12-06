<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;

/** Closed transport syntax only; Core owns window admission, current access and ordering. */
final class OccurrenceQueryInput
{
    public static function forExport(
        Request $request,
        OccurrenceQuery $defaults,
        ?DateTimeImmutable $now = null,
    ): OccurrenceQuery {
        QuerySyntax::validate(
            $request,
            [
                'dateFrom',
                'dateUntil',
                'dateMode',
                'timezone',
                'locale',
                'q',
                'sort',
                'track',
                'format',
                'room',
                'language',
                'category',
                'location',
                'favorites',
                'temporal',
            ],
        );
        if ('auto' === $request->query->get('temporal')) {
            throw new InvalidInput('reader.invalid_filter');
        }

        if (null !== $now && $defaults->rollingExport) {
            $defaults = OccurrenceQuery::forExport(
                $now,
                (new LocalTimeResolver())
                    ->timezone((string) $request->query->get('timezone', $defaults->timezone))->getName(),
                $defaults->locale,
            );
        }

        $query = self::from($request, $defaults);
        $explicit = $request->query->has('dateFrom') || $request->query->has('dateUntil');
        $query = $query->withExportWindow($query->dateFrom, $query->dateUntil, !$explicit && $defaults->rollingExport);

        return !$explicit && $defaults->collectionWindow ? $query->withCollectionWindow() : $query;
    }

    public static function from(Request $request, ?OccurrenceQuery $defaults = null): OccurrenceQuery
    {
        [$query, $sets] = self::parameters($request);
        if (isset($query['pageSize']) && !preg_match('/\A[1-9][0-9]{0,2}\z/', $query['pageSize'])) {
            throw new InvalidInput('reader.invalid_request');
        }

        foreach (['favorites', 'filterOptions', 'collectionWindow', 'dayCounts'] as $key) {
            if (isset($query[$key]) && !\in_array($query[$key], ['0', '1'], true)) {
                throw new InvalidInput('reader.invalid_filter');
            }
        }
        if ('1' === ($query['collectionWindow'] ?? '0') && isset($query['dateFrom'])) {
            throw new InvalidInput('reader.invalid_request');
        }

        return new OccurrenceQuery(
            $query['dateFrom'] ?? $defaults->dateFrom ?? '',
            $query['dateUntil'] ?? $defaults->dateUntil ?? '',
            $query['timezone'] ?? $defaults->timezone ?? 'UTC',
            $query['locale'] ?? $defaults->locale ?? 'en',
            isset($query['pageSize']) ? (int) $query['pageSize'] : ($defaults->pageSize ?? 30),
            $query['after'] ?? null,
            new OccurrenceFilters(
                $sets['track'] ?? [],
                $sets['format'] ?? [],
                $sets['room'] ?? [],
                $sets['language'] ?? [],
                '1' === ($query['favorites'] ?? '0'),
                '1' === ($query['filterOptions'] ?? '0'),
                $query['temporal'] ?? null,
                $sets['category'] ?? [],
                $sets['location'] ?? [],
                $query['dateMode'] ?? null,
                '1' === ($query['dayCounts'] ?? '0'),
            ),
            '1' === ($query['collectionWindow'] ?? '0'),
            $query['q'] ?? '',
            $query['sort'] ?? 'date',
            PublicationReadShape::tryFrom($query['representation'] ?? $defaults->representation->value ?? 'full')
            ?? throw new InvalidInput('reader.invalid_request'),
        );
    }

    /** @param list<string> $allowed
     * @return array{array<string,string>,array<string,list<string>>}
     */
    private static function parameters(
        Request $request,
        array $allowed = [
            'dateFrom',
            'dateUntil',
            'dateMode',
            'timezone',
            'locale',
            'pageSize',
            'after',
            'q',
            'sort',
            'track',
            'format',
            'room',
            'language',
            'category',
            'location',
            'favorites',
            'filterOptions',
            'temporal',
            'collectionWindow',
            'dayCounts',
            'representation',
        ],
    ): array {
        QuerySyntax::validate($request, $allowed);
        $query = $request->query->all();
        if (array_key_exists('dateFrom', $query) !== array_key_exists('dateUntil', $query)) {
            throw new InvalidInput('reader.invalid_request');
        }
        $strings = [];
        $sets = [];
        foreach ($query as $key => $value) {
            if (\in_array($key, ['track', 'format', 'room', 'language', 'category', 'location'], true)) {
                $sets[$key] = QuerySyntax::filterValues($value);
                continue;
            }
            if (!\is_string($value)) {
                throw new InvalidInput('reader.invalid_request');
            }
            $strings[(string) $key] = $value;
        }

        return [$strings, $sets];
    }

    public static function history(
        Request $request,
        string $timezone = 'UTC',
        string $locale = 'en',
    ): OccurrenceHistoryQuery {
        [$query, $sets] = self::parameters(
            $request,
            [
                'timezone',
                'locale',
                'pageSize',
                'asOf',
                'after',
                'before',
                'track',
                'format',
                'room',
                'language',
                'category',
                'location',
                'favorites',
                'filterOptions',
                'temporal',
                'representation',
            ],
        );
        if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['pageSize'] ?? '30')) {
            throw new InvalidInput('reader.invalid_request');
        }
        foreach (['favorites', 'filterOptions'] as $key) {
            if (isset($query[$key]) && !\in_array($query[$key], ['0', '1'], true)) {
                throw new InvalidInput('reader.invalid_filter');
            }
        }

        return new OccurrenceHistoryQuery(
            $query['timezone'] ?? $timezone, $query['locale'] ?? $locale, (int) ($query['pageSize'] ?? 30),
            $query['asOf'] ?? null, $query['after'] ?? null, $query['before'] ?? null,
            new OccurrenceFilters(
                $sets['track'] ?? [],
                $sets['format'] ?? [],
                $sets['room'] ?? [],
                $sets['language'] ?? [],
                '1' === ($query['favorites'] ?? '0'),
                '1' === ($query['filterOptions'] ?? '0'),
                $query['temporal'] ?? null,
                $sets['category'] ?? [],
                $sets['location'] ?? [],
            ),
            PublicationReadShape::tryFrom($query['representation'] ?? 'full') ?? throw new InvalidInput(
                'reader.invalid_request',
            ),
        );
    }
}
