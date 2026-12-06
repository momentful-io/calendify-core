<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use DateTimeImmutable;
use DateTimeZone;

/** Completed occurrences, newest start first, without an artificial historical date horizon. */
final readonly class OccurrenceHistoryQuery
{
    public function __construct(
        public string $timezone = 'UTC',
        public string $locale = 'en',
        public int $pageSize = 30,
        public ?string $asOf = null,
        public ?string $after = null,
        public ?string $before = null,
        public OccurrenceFilters $filters = new OccurrenceFilters(),
        public PublicationReadShape $representation = PublicationReadShape::Full,
    ) {
        if ($pageSize < 1 || $pageSize > 100 || \strlen($timezone) > 64
            || \strlen($locale) > 35
            || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)
            || !$this->validFilters($filters)) {
            throw new InvalidInput('reader.invalid_request');
        }
        $this->validatePagination();
        $this->validateCutoff();
    }

    private function validFilters(OccurrenceFilters $filters): bool
    {
        return \in_array($filters->temporal, [null, 'all', 'past'], true) && 'starts' !== $filters->dateMode
            && !$filters->dayCounts;
    }

    private function validatePagination(): void
    {
        if ((null !== $this->after && null !== $this->before)
            || (null === $this->asOf
                && (null !== $this->after
                    || null !== $this->before))) {
            throw new InvalidInput('reader.invalid_request');
        }
        $this->validateCursor($this->after);
        $this->validateCursor($this->before);
    }

    private function validateCursor(?string $cursor): void
    {
        if (null !== $cursor && ('' === $cursor || \strlen($cursor) > 4096)) {
            throw new InvalidInput('reader.invalid_request');
        }
    }

    private function validateCutoff(): void
    {
        if (null !== $this->asOf) {
            $instant = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $this->asOf, new DateTimeZone('UTC'));
            if (false === $instant || $instant->format('Y-m-d\TH:i:s.u\Z') !== $this->asOf) {
                throw new InvalidInput('reader.invalid_request');
            }
        }
    }

    public function withRepresentation(PublicationReadShape $representation): self
    {
        return new self(
            $this->timezone,
            $this->locale,
            $this->pageSize,
            $this->asOf,
            $this->after,
            $this->before,
            $this->filters,
            $representation,
        );
    }

    public function at(DateTimeImmutable $now): self
    {
        $asOf = $this->asOf ?? $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        if (new DateTimeImmutable($asOf) > $now) {
            throw new InvalidInput('reader.invalid_request');
        }

        return new self(
            $this->timezone,
            strtolower($this->locale),
            $this->pageSize,
            $asOf,
            $this->after,
            $this->before,
            $this->filters,
            $this->representation,
        );
    }
}
