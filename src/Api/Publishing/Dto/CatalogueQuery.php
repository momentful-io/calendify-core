<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;

/** Identity search; date criteria select identities without returning expanded occurrences.
 * Text uses native word prefixes across all effective translations, independently of display locale.
 * All terms match within one translation; native relevance uses its best score and immutable identity ties.
 */
final readonly class CatalogueQuery
{
    public const array KINDS = ['all', 'content', 'collection', 'publisher'];
    public const array SORTS = ['relevance', 'newest', 'popular', 'random', 'date'];
    public const array PERSONAL_SCOPES = ['owned', 'subscriptions', 'favorites'];
    public const array TIME_STATES = ['current', 'future', 'upcoming'];
    public const int MAX_TEXT_LENGTH = 200;
    public const int MAX_LOCALE_LENGTH = 35;
    public const int MAX_CURSOR_LENGTH = 4096;
    public const int MAX_PAGE_SIZE = 100;
    public const int SEED_MIN_LENGTH = 16;
    public const int SEED_MAX_LENGTH = 64;
    public const string SEED_PATTERN = '[A-Za-z0-9_-]{' . self::SEED_MIN_LENGTH . ',' . self::SEED_MAX_LENGTH . '}';

    public const int MAX_PAGE = 1000000;
    public string $text;
    /** @var non-empty-list<Identity>|null Explicit canonical schedule scope; null is global. */
    public ?array $schedules;
    public ?string $postalCode;
    /** @var non-empty-array<string,string>|null */
    public ?array $attributes;
    public ?string $seed;
    public string $timezone;

    /** @param array<array-key,mixed>|null $schedules
     * @param array<array-key,mixed>|null $attributes
     */
    public function __construct(
        string $text = '',
        public string $kind = 'all',
        public string $sort = 'relevance',
        public string $locale = 'en',
        public int $pageSize = 20,
        public ?string $cursor = null,
        public ?string $type = null,
        public ?Identity $category = null,
        public ?Identity $location = null,
        public ?CatalogueDateFilter $dates = null,
        ?array $schedules = null,
        public ?CountryCode $country = null,
        ?string $postalCode = null,
        ?array $attributes = null,
        ?string $seed = null,
        ?string $timezone = null,
        public ?string $personal = null,
        public ?Identity $similarTo = null,
        public ?string $timeState = null,
        public bool $featured = false,
        public ?Identity $publisher = null,
        public ?Identity $context = null,
        public ?Identity $owner = null,
        public ?Identity $mainCollection = null,
        public ?int $page = null,
    ) {
        if (null !== $page && ($page < 1 || $page > self::MAX_PAGE || null !== $cursor)) {
            throw new InvalidInput('catalogue.invalid_page');
        }
        $this->schedules = $this->scheduleSet($schedules);
        $this->attributes = $this->attributeSet($type, $attributes);
        $this->postalCode = $this->postalKey($country, $postalCode);
        $this->selection($kind, $sort, $pageSize, $type);
        $this->seed = $this->randomSeed($sort, $seed);
        $this->timezone = $this->orderTimezone($timezone);
        $this->selectionScopes($personal, $timeState);
        $this->text = $this->searchText($text, $locale, $cursor);
        if (\count($this->terms()) > 16) {
            throw new InvalidInput('catalogue.invalid_query');
        }
    }

    /** @param array<array-key,mixed>|null $values
     * @return non-empty-list<Identity>|null
     */
    private function scheduleSet(?array $values): ?array
    {
        if (null === $values) {
            return null;
        }
        if (!array_is_list($values) || [] === $values || \count($values) > 100) {
            throw new InvalidInput('catalogue.invalid_schedule_scope');
        }
        $ids = [];
        foreach ($values as $id) {
            if (!$id instanceof Identity) {
                throw new InvalidInput('catalogue.invalid_schedule_scope');
            }
            $ids[(string) $id] = $id;
        }
        ksort($ids, SORT_STRING);

        return array_values($ids);
    }

    /** @param array<array-key,mixed>|null $values
     * @return non-empty-array<string,string>|null
     */
    private function attributeSet(?string $type, ?array $values): ?array
    {
        if (null === $values) {
            return null;
        }
        if (null === $type || [] === $values || \count($values) > 16) {
            throw new InvalidInput('catalogue.invalid_attributes');
        }
        $attributes = [];
        foreach ($values as $key => $value) {
            $this->validateAttributeEntry($type, $key, $value);
            $attributes[$key] = $value;
        }
        ksort($attributes, SORT_STRING);

        return $attributes;
    }

    /** @phpstan-assert non-empty-string $key
     * @phpstan-assert non-empty-string $value
     */
    private function validateAttributeEntry(string $type, mixed $key, mixed $value): void
    {
        if (!\is_string($key) || !preg_match('/\A[a-z][a-z0-9_.-]{2,127}\z/', $key)
            || !str_starts_with(
                $key,
                $type . '.',
            )
            || !\is_string($value)
            || '' === $value
            || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > 64
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidInput('catalogue.invalid_attributes');
        }
    }

    private function postalKey(?CountryCode $country, ?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        return LocationDetails::postalKey(
            $country ?? throw new InvalidInput('catalogue.postal_country_required'),
            $value,
        );
    }

    private function selection(string $kind, string $sort, int $pageSize, ?string $type): void
    {
        if (!\in_array($kind, self::KINDS, true) || !\in_array($sort, self::SORTS, true)
            || $pageSize < 1
            || $pageSize > self::MAX_PAGE_SIZE
            || (null !== $type && !preg_match('/\A[a-z][a-z0-9_.-]{1,127}\z/', $type))) {
            throw new InvalidInput('catalogue.invalid_query');
        }
        $this->capabilities($kind);
    }

    private function capabilities(string $kind): void
    {
        if ('publisher' === $kind && $this->featured) {
            throw new InvalidInput('catalogue.invalid_query');
        }
        if ('publisher' === $kind && $this->publicationOnly()) {
            throw new InvalidInput('catalogue.invalid_query');
        }
        if ('collection' === $kind && null !== $this->schedules) {
            throw new InvalidInput('catalogue.invalid_schedule_scope');
        }
        if ('content' === $kind && 'subscriptions' === $this->personal) {
            throw new InvalidInput('catalogue.invalid_personal_scope');
        }
    }

    /** Whether the current criteria exclude publisher-only results, independently of the selected kind. */
    public function publicationOnly(): bool
    {
        return $this->featured
            || array_any(
                [
                    $this->type,
                    $this->category,
                    $this->location,
                    $this->dates,
                    $this->schedules,
                    $this->country,
                    $this->attributes,
                    $this->personal,
                    $this->similarTo,
                    $this->timeState,
                    $this->publisher,
                    $this->context,
                    $this->owner,
                    $this->mainCollection,
                ],
                static fn(mixed $value): bool => null !== $value,
            );
    }

    private function randomSeed(string $sort, ?string $seed): ?string
    {
        if ((null !== $seed && !preg_match('/\A' . self::SEED_PATTERN . '\z/', $seed))
            || ('random' === $sort
                && null === $seed)) {
            throw new InvalidInput('catalogue.invalid_random_seed');
        }

        return 'random' === $sort ? $seed : null;
    }

    private function orderTimezone(?string $timezone): string
    {
        if (null !== $timezone && null !== $this->dates && $timezone !== $this->dates->timezone) {
            throw new InvalidInput('catalogue.invalid_dates');
        }
        $timezone ??= null === $this->dates ? 'UTC' : $this->dates->timezone;
        (new LocalTimeResolver())->timezone($timezone);

        return $timezone;
    }

    private function selectionScopes(?string $personal, ?string $timeState): void
    {
        if (null !== $this->context
            && (!\in_array($this->kind, ['all', 'collection'], true)
                || null !== $this->schedules)) {
            throw new InvalidInput('catalogue.invalid_context_scope');
        }

        if (null !== $personal && !\in_array($personal, self::PERSONAL_SCOPES, true)) {
            throw new InvalidInput('catalogue.invalid_personal_scope');
        }
        if (!\in_array($timeState, [null, ...self::TIME_STATES], true)) {
            throw new InvalidInput('catalogue.invalid_time_state');
        }
    }

    /** Validate search syntax and normalize whitespace once at the Core boundary. */
    private function searchText(string $text, string $locale, ?string $cursor): string
    {
        if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_TEXT_LENGTH
            || \strlen($locale) > self::MAX_LOCALE_LENGTH
            || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)
            || (null !== $cursor && ('' === $cursor || \strlen($cursor) > self::MAX_CURSOR_LENGTH))) {
            throw new InvalidInput('catalogue.invalid_query');
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** @return list<string> Unicode word prefixes, required together; punctuation is not a query operator. */
    public function terms(): array
    {
        preg_match_all('/[\p{L}\p{N}_][\p{L}\p{N}\p{M}_]*/u', $this->text, $words);

        return array_values(array_unique($words[0]));
    }

    /** Bind shared selection options to the canonical authored family chosen by the operation. */
    public function forKind(string $kind): self
    {
        return new self(
            text: $this->text,
            kind: $kind,
            sort: $this->sort,
            locale: $this->locale,
            pageSize: $this->pageSize,
            cursor: $this->cursor,
            type: $this->type,
            category: $this->category,
            location: $this->location,
            dates: $this->dates,
            schedules: $this->schedules,
            country: $this->country,
            postalCode: $this->postalCode,
            attributes: $this->attributes,
            seed: $this->seed,
            timezone: $this->timezone,
            personal: $this->personal,
            similarTo: $this->similarTo,
            timeState: $this->timeState,
            featured: $this->featured,
            publisher: $this->publisher,
            context: $this->context,
            owner: $this->owner,
            mainCollection: $this->mainCollection,
            page: $this->page,
        );
    }

    /** @return non-empty-list<string> Candidate resource families, never related metadata. */
    public function kinds(): array
    {
        if ('publisher' === $this->kind) {
            return ['publisher'];
        }

        return 'all' === $this->kind && !$this->publicationOnly() ? ['publication', 'publisher'] : ['publication'];
    }

    /** Current means known running UTC intervals or current civil all-day intervals, never an invented end. */
    public function matchesTime(OccurrenceTime $time, DateTimeImmutable $now): bool
    {
        if (null === $this->timeState) {
            return true;
        }
        $state = $time->stateAt($now, $this->timezone);

        return match ($this->timeState) {
            'current' => \in_array($state, ['live', 'current'], true),
            'upcoming' => \in_array($state, ['future', 'live', 'current'], true),
            default => 'future' === $state,
        };
    }

    /** @return array{string,string,string,string,int,?string,?string,?string,?array{?string,?string,string,string,?string},?non-empty-list<string>,?string,?string,?non-empty-array<string,string>,?string,?string,?string,?string,17?:?string,18?:string,19?:string,20?:string,21?:string,22?:string,23?:string,24?:string,25?:string,26?:string} */
    public function context(): array
    {
        $context = [
            $this->text,
            $this->kind,
            $this->sort,
            strtolower($this->locale),
            $this->pageSize,
            $this->type,
            $this->category?->__toString(),
            $this->location?->__toString(),
            $this->dates?->context(),
            null === $this->schedules ? null : array_map(strval(...), $this->schedules),
            $this->country?->value,
            $this->postalCode,
            $this->attributes,
            $this->seed,
            'date' === $this->sort || null !== $this->timeState ? $this->timezone : null,
            $this->personal,
            $this->similarTo?->__toString(),
        ];

        if ($this->featured) {
            $context = [...$context, $this->timeState, 'featured/1'];
        } elseif (null !== $this->timeState) {
            $context[] = $this->timeState;
        }

        foreach (
            [
                'publisher/1' => $this->publisher,
                'context/1' => $this->context,
                'owner/1' => $this->owner,
                'main-collection/1' => $this->mainCollection,
            ] as $label => $identity
        ) {
            if (null !== $identity) {
                $context = [...$context, $label, (string) $identity];
            }
        }

        return $context;
    }
}
