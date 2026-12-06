<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Shared\Text\PublicationTexts;

/** Input selecting language, filters and bounded navigation for a programme's authored outline. */
final readonly class ProgrammeOutlineQuery
{
    public OccurrenceFilters $filters;
    public string $text;

    /** @param array<array-key,mixed> $categories
     * @param array<array-key,mixed> $locations
     */
    public function __construct(
        public string $locale = 'en',
        public int $pageSize = 25,
        public ?string $cursor = null,
        array $categories = [],
        array $locations = [],
        string $text = '',
        public string $sort = 'date',
        bool $options = false,
        public PublicationReadShape $representation = PublicationReadShape::Full,
    ) {
        if ($pageSize < 1 || $pageSize > 100 || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)
            || \strlen($locale) > 35
            || (null !== $cursor && ('' === $cursor || \strlen($cursor) > 4096))
            || !\in_array($sort, ['date', 'relevance', 'popular'], true)) {
            throw new InvalidInput('programme.invalid_query');
        }
        $this->filters = new OccurrenceFilters(options: $options, categories: $categories, locations: $locations);
        $this->text = PublicationTexts::searchText($text);
    }

    public function withRepresentation(PublicationReadShape $representation): self
    {
        return new self(
            $this->locale, $this->pageSize, $this->cursor, $this->filters->categories, $this->filters->locations,
            $this->text, $this->sort, $this->filters->options, $representation,
        );
    }

    /** @return array<string,mixed> Default logical-day ordering keeps its existing cursor binding. */
    public function selectionValues(): array
    {
        return $this->filters->valuesForQuery() + array_filter([
            'q' => '' === $this->text ? null : $this->text,
            'sort' => 'date' === $this->sort ? null : $this->sort,
            'representation' => PublicationReadShape::Full === $this->representation ? null
                : $this->representation->value,
        ], static fn(?string $value): bool => null !== $value);
    }
}
