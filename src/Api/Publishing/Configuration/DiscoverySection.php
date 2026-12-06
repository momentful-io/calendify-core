<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Value\Identity;

/** Trusted section configuration, never a client query language or installed-package catalogue. */
final readonly class DiscoverySection
{
    /** @var non-empty-array<string,string> */
    public array $titles;
    public string $providerKey;
    private CatalogueQuery $selection;

    /** @param array<string,string> $titles
     * @param array<string,mixed> $filters fixed supported CatalogueQuery criteria, not SQL/operators
     */
    public function __construct(
        public string $key,
        string $providerKey,
        array $titles,
        public bool $enabled = true,
        public int $pageSize = 20,
        array $filters = [],
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_-]{1,63}\z/', $key)
            || !preg_match(
                '/\A[a-z][a-z0-9_.-]{1,127}\z/',
                $providerKey,
            )
            || $pageSize < 1
            || $pageSize > 100
            || [] === $titles
            || count($titles) > 32) {
            throw new InvalidInput('discovery.invalid_section');
        }
        $this->titles = $this->titleMap($titles);
        $this->providerKey = \in_array($providerKey, ['recent', 'popular', 'random', 'programmes'], true) ? 'calendify.'
            . $providerKey : $providerKey;
        $this->selection = $this->selection($filters);
    }

    /** @param non-empty-array<string,string> $titles
     * @return non-empty-array<string,string>
     */
    private function titleMap(array $titles): array
    {
        $normalized = [];
        foreach ($titles as $locale => $title) {
            if (!preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)
                || isset(
                    $normalized[strtolower(
                        $locale,
                    )],
                )
                || '' === trim($title)
                || !mb_check_encoding($title, 'UTF-8')
                || mb_strlen($title) > 160) {
                throw new InvalidInput('discovery.invalid_title');
            }
            $normalized[strtolower($locale)] = $title;
        }
        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    /** @param array<string,mixed> $filters */
    private function selection(array $filters): CatalogueQuery
    {
        if ([] !== array_diff(
            array_keys($filters),
            [
                'text',
                'kind',
                'type',
                'category',
                'location',
                'dates',
                'schedules',
                'country',
                'postalCode',
                'attributes',
                'timeState',
                'timezone',
                'featured',
            ],
        )) {
            throw new InvalidInput('discovery.invalid_filter');
        }
        foreach (['category', 'location'] as $reference) {
            if (isset($filters[$reference])) {
                $filters[$reference] = Identity::fromString($filters[$reference]);
            }
        }
        if (isset($filters['schedules'])) {
            $filters['schedules'] = array_map(Identity::fromString(...), $filters['schedules']);
        }
        if (isset($filters['country'])) {
            $filters['country'] = new CountryCode($filters['country']);
        }
        if (isset($filters['dates'])) {
            $filters['dates'] = new CatalogueDateFilter(...$filters['dates']);
        }

        return new CatalogueQuery(...($filters + ['kind' => 'collection']));
    }

    /** @param array<string,mixed> $definition */
    public static function fromArray(array $definition): self
    {
        if (!isset($definition['key'], $definition['provider'], $definition['titles'])
            || [] !== array_diff(
                array_keys($definition),
                ['key', 'provider', 'titles', 'enabled', 'page_size', 'filters'],
            )) {
            throw new InvalidInput('discovery.invalid_section');
        }

        return new self(
            $definition['key'], $definition['provider'], $definition['titles'], $definition['enabled'] ?? true,
            $definition['page_size'] ?? 20, $definition['filters'] ?? [],
        );
    }

    /** @return list<array<string,mixed>> */
    public static function defaults(): array
    {
        return [
            ['key' => 'popular', 'provider' => 'popular', 'titles' => ['en' => 'Popular', 'de' => 'Beliebt']],
            ['key' => 'new', 'provider' => 'recent', 'titles' => ['en' => 'New', 'de' => 'Neu']],
            ['key' => 'random', 'provider' => 'random', 'titles' => ['en' => 'Random', 'de' => 'Zufällig']],
            [
                'key' => 'programmes',
                'provider' => 'programmes',
                'titles' => ['en' => 'Programmes', 'de' => 'Programme'],
            ],
            [
                'key' => 'owned',
                'provider' => 'calendify.owned',
                'titles' => ['en' => 'My lists', 'de' => 'Meine Listen'],
            ],
            [
                'key' => 'subscriptions',
                'provider' => 'calendify.subscriptions',
                'titles' => ['en' => 'My subscriptions', 'de' => 'Meine Abonnements'],
            ],
            [
                'key' => 'favorites',
                'provider' => 'calendify.favorites',
                'titles' => ['en' => 'My favorites', 'de' => 'Meine Favoriten'],
            ],
        ];
    }

    public function label(string $locale): string
    {
        return $this->titles[strtolower($locale)] ?? $this->titles[strtolower(explode('-', $locale)[0])]
            ?? $this->titles['en'] ?? array_values($this->titles)[0];
    }

    public function fingerprint(): string
    {
        return hash(
            'sha256',
            json_encode(
                [
                    'discovery-section/1',
                    $this->key,
                    $this->providerKey,
                    $this->titles,
                    $this->enabled,
                    $this->pageSize,
                    $this->selection->context(),
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    public function query(
        string $locale,
        ?int $pageSize = null,
        ?string $cursor = null,
        ?string $seed = null,
        string $sort = 'newest',
        ?string $personal = null,
        ?string $timezone = null,
        ?int $page = null,
    ): CatalogueQuery {
        $q = $this->selection;

        return new CatalogueQuery(
            $q->text,
            $q->kind,
            $sort,
            $locale,
            $pageSize ?? $this->pageSize,
            $cursor,
            $q->type,
            $q->category,
            $q->location,
            $q->dates,
            $q->schedules,
            $q->country,
            $q->postalCode,
            $q->attributes,
            $seed,
            $timezone ?? $q->timezone,
            personal: $personal,
            timeState: $q->timeState,
            featured: $q->featured,
            page: $page,
        );
    }
}
