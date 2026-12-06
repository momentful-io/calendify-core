<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** OR within each exact-value set, AND between sets; absent metadata does not match. */
final readonly class OccurrenceFilters
{
    public const int MAX_VALUES = 32;
    public const int MAX_VALUE_LENGTH = 255;
    public const int MAX_LANGUAGE_LENGTH = 35;

    /** @var list<string> */
    public array $tracks;
    /** @var list<string> */
    public array $formats;
    /** @var list<string> */
    public array $rooms;
    /** @var list<string> */
    public array $languages;
    /** @var list<string> */
    public array $categories;
    /** @var list<string> */
    public array $locations;

    /** @param array<array-key,mixed> $tracks
     * @param array<array-key,mixed> $formats
     * @param array<array-key,mixed> $rooms
     * @param array<array-key,mixed> $languages
     * @param array<array-key,mixed> $categories
     * @param array<array-key,mixed> $locations
     */
    public function __construct(
        array $tracks = [],
        array $formats = [],
        array $rooms = [],
        array $languages = [],
        public bool $favoritesOnly = false,
        public bool $options = false,
        public ?string $temporal = null,
        array $categories = [],
        array $locations = [],
        public ?string $dateMode = null,
        public bool $dayCounts = false,
    ) {
        if (!\in_array($temporal, [null, 'all', 'auto', 'not_past', 'past', 'live'], true)
            || !\in_array(
                $dateMode,
                [null, 'overlap', 'starts'],
                true,
            )) {
            throw new InvalidInput('reader.invalid_filter');
        }
        $this->tracks = $this->values($tracks);
        $this->formats = $this->values($formats);
        $this->rooms = $this->identities($rooms);
        $this->categories = $this->identities($categories);
        $this->locations = $this->identities($locations);
        $this->languages = $this->values(array_map(static function (string $value): string {
            if (!preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $value)
                || \strlen($value) > self::MAX_LANGUAGE_LENGTH) {
                throw new InvalidInput('reader.invalid_filter');
            }

            return strtolower($value);
        }, $this->values($languages)));
    }

    /** @param array<array-key,mixed> $values
     * @return list<string>
     */
    private function values(array $values): array
    {
        if (!array_is_list($values) || \count($values) > self::MAX_VALUES) {
            throw new InvalidInput('reader.invalid_filter');
        }
        foreach ($values as $value) {
            if (!\is_string($value) || '' === $value || mb_strlen($value, 'UTF-8') > self::MAX_VALUE_LENGTH
                || !mb_check_encoding($value, 'UTF-8')
                || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new InvalidInput('reader.invalid_filter');
            }
        }
        $values = array_values(array_unique($values));
        sort($values, \SORT_STRING);

        return $values;
    }

    /** @param array<array-key,mixed> $values
     * @return list<string>
     */
    private function identities(array $values): array
    {
        return $this->values(
            array_map(static fn(string $value): string => (string) Identity::fromString($value), $this->values($values)),
        );
    }

    public function requiresSelection(): bool
    {
        return $this->needsMetadata() || $this->favoritesOnly || $this->dayCounts || 'starts' === $this->dateMode
            || \in_array($this->temporal, ['auto', 'not_past', 'past', 'live'], true);
    }

    public function needsMetadata(): bool
    {
        return $this->options || [] !== $this->tracks || [] !== $this->formats || [] !== $this->rooms
            || [] !== $this->languages
            || [] !== $this->categories
            || [] !== $this->locations;
    }

    public function withTemporal(string $temporal): self
    {
        return new self(
            $this->tracks,
            $this->formats,
            $this->rooms,
            $this->languages,
            $this->favoritesOnly,
            $this->options,
            $temporal,
            $this->categories,
            $this->locations,
            $this->dateMode,
            $this->dayCounts,
        );
    }

    public function withFavorites(bool $only = true): self
    {
        return new self(
            $this->tracks,
            $this->formats,
            $this->rooms,
            $this->languages,
            $only,
            $this->options,
            $this->temporal,
            $this->categories,
            $this->locations,
            $this->dateMode,
            $this->dayCounts,
        );
    }

    /** Null/default keeps the overlap semantics; explicit overlap survives UI continuations. */
    public function withDateMode(string $mode): self
    {
        return new self(
            $this->tracks,
            $this->formats,
            $this->rooms,
            $this->languages,
            $this->favoritesOnly,
            $this->options,
            $this->temporal,
            $this->categories,
            $this->locations,
            $mode,
            $this->dayCounts,
        );
    }

    public function withDayCounts(bool $include = true): self
    {
        return new self(
            $this->tracks,
            $this->formats,
            $this->rooms,
            $this->languages,
            $this->favoritesOnly,
            $this->options,
            $this->temporal,
            $this->categories,
            $this->locations,
            $this->dateMode,
            $include,
        );
    }

    /** @return array<string,mixed> Canonical query/cursor values, with no supplied authority. */
    public function valuesForQuery(): array
    {
        return array_filter([
            'track' => $this->tracks,
            'format' => $this->formats,
            'room' => $this->rooms,
            'language' => $this->languages,
            'category' => $this->categories,
            'location' => $this->locations,
            'favorites' => $this->favoritesOnly ? '1' : null,
            'filterOptions' => $this->options ? '1' : null,
            'temporal' => $this->temporal,
            'dateMode' => $this->dateMode,
            'dayCounts' => $this->dayCounts ? '1' : null,
        ], static fn(mixed $value): bool => null !== $value && [] !== $value);
    }
}
