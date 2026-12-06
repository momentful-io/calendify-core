<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Value\Identity;
use Symfony\Component\HttpFoundation\Request;

/** Section clients select language/page/seed, never replace configured scope or rank. */
final class DiscoveryQueryInput
{
    /** @return array{locale:string,pageSize:?int,cursor:?string,seed:?string,language?:string,timezone?:string,exclude?:list<Identity>,page?:int} */
    public static function from(Request $request, string $locale = 'en', bool $listing = false): array
    {
        $query = CatalogueQueryInput::query(
            $request,
            $listing ? ['locale'] : ['locale', 'limit', 'cursor', 'seed', 'language', 'timezone', 'exclude', 'page'],
        );
        $locale = $query['locale'] ?? $locale;
        self::validatePage($query, $locale);

        $result = [
            'locale' => $locale,
            'pageSize' => isset($query['limit']) ? (int) $query['limit'] : null,
            'cursor' => $query['cursor'] ?? null,
            'seed' => $query['seed'] ?? null,
        ];
        $page = CatalogueQueryInput::page($query);
        if (null !== $page) {
            $result['page'] = $page;
        }
        if (isset($query['language'])) {
            new CatalogueQuery(locale: $query['language']);
            $result['language'] = $query['language'];
        }
        if (isset($query['timezone'])) {
            new CatalogueQuery(timezone: $query['timezone']);
            $result['timezone'] = $query['timezone'];
        }
        if (isset($query['exclude'])) {
            $result['exclude'] = array_map(Identity::fromString(...), explode(',', $query['exclude']));
        }

        return $result;
    }

    /** @param array<string,string> $query */
    private static function validatePage(array $query, string $locale): void
    {
        if (!preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale) || strlen($locale) > 35
            || (isset($query['limit']) && !preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit']))) {
            throw new InvalidInput('request.invalid');
        }
    }
}
