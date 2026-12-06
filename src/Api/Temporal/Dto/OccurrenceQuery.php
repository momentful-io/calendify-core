<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRun;
use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\Text\PublicationTexts;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeImmutable;
use DateTimeZone;

/** Bounded raw request; Core derives coherent date/UTC bounds within validated request bounds.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") Typed request values and convenience factories share this public DTO.
 */
final readonly class OccurrenceQuery
{
    public const int DEFAULT_DAYS = 90;
    public const int MAX_PAGE_SIZE = 100;
    public const int MAX_CURSOR_LENGTH = 4096;
    public const int MAX_TIMEZONE_LENGTH = 64;
    public const int MAX_LOCALE_LENGTH = 35;

    public string $text;

    public function __construct(
        public string $dateFrom,
        public string $dateUntil,
        public string $timezone = 'UTC',
        public string $locale = 'en',
        public int $pageSize = 30,
        public ?string $after = null,
        public OccurrenceFilters $filters = new OccurrenceFilters(),
        public bool $collectionWindow = false,
        string $text = '',
        public string $sort = 'date',
        public PublicationReadShape $representation = PublicationReadShape::Full,
        public bool $rollingExport = false,
    ) {
        $this->validateSelection($locale, $sort);
        $this->text = PublicationTexts::searchText($text);
        if (10 !== \strlen($dateFrom) || 10 !== \strlen($dateUntil) || \strlen($timezone) > self::MAX_TIMEZONE_LENGTH
            || $pageSize < 1
            || $pageSize > self::MAX_PAGE_SIZE
            || (null !== $after && ('' === $after || \strlen($after) > self::MAX_CURSOR_LENGTH))) {
            throw new InvalidInput('reader.invalid_request');
        }
    }

    private function validateSelection(string $locale, string $sort): void
    {
        if (\strlen($locale) > self::MAX_LOCALE_LENGTH
            || !preg_match(
                '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/',
                $locale,
            )
            || !\in_array($sort, ['date', 'relevance', 'popular'], true)) {
            throw new InvalidInput('reader.invalid_request');
        }
    }

    /** Default shared occurrence window; explicit query dates still pass through Core admission. */
    public static function upcoming(
        DateTimeImmutable $now,
        string $timezone = 'UTC',
        string $locale = 'en',
        int $days = self::DEFAULT_DAYS,
    ): self {
        self::validateDays($days);
        $from = CivilDate::fromString($now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'));

        return new self((string) $from, (string) $from->plusDays($days), $timezone, $locale);
    }

    private static function validateDays(int $days): void
    {
        if ($days < 1 || $days > ReadWindow::MAX_DAYS) {
            throw new InvalidInput('reader.invalid_window');
        }
    }

    /** Rolling ICS default: four weeks of history and twelve calendar months ahead. */
    public static function forExport(DateTimeImmutable $now, string $timezone = 'UTC', string $locale = 'en'): self
    {
        $today = CivilDate::fromString($now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'));

        return new self(
            (string) $today->plusDays(-28),
            (string) $today->plusMonths(12),
            $timezone,
            $locale,
            rollingExport: true,
        );
    }

    /** Complete authored source scope; Core derives its finite envelope or asks for explicit dates. */
    public static function forSourceExport(
        DateTimeImmutable $now,
        string $timezone = 'UTC',
        string $locale = 'en',
    ): self {
        $today = CivilDate::fromString($now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'));

        return (new self((string) $today, (string) $today->plusDays(1), $timezone, $locale))->withCollectionWindow();
    }

    /** Explicitly request generic maintained collection defaults; access stays with the Core reader. */
    public function withCollectionWindow(): self
    {
        return new self(
            $this->dateFrom,
            $this->dateUntil,
            $this->timezone,
            $this->locale,
            $this->pageSize,
            $this->after,
            $this->filters,
            true,
            $this->text,
            $this->sort,
            $this->representation,
            $this->rollingExport,
        );
    }

    /** Current Core-derived span at the original start, including archived or future programmes. */
    public static function forProgrammeRun(ProgrammeRun $run, string $locale = 'en'): self
    {
        if ('active' !== $run->state || null === $run->programme || null === $run->spanDays) {
            throw new OperationFailed(
                'export.programme_span_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return new self(
            $run->anchorDate,
            (string) CivilDate::fromString($run->anchorDate)->plusDays(max(1, $run->spanDays)),
            $run->timezone,
            $locale,
        );
    }

    public function withFilters(OccurrenceFilters $filters): self
    {
        return new self(
            $this->dateFrom,
            $this->dateUntil,
            $this->timezone,
            $this->locale,
            $this->pageSize,
            $this->after,
            $filters,
            $this->collectionWindow,
            $this->text,
            $this->sort,
            $this->representation,
            $this->rollingExport,
        );
    }

    /** Narrow editorial loading before SQL hydration; the existing full contract remains the default. */
    public function withRepresentation(PublicationReadShape $representation): self
    {
        return new self(
            $this->dateFrom, $this->dateUntil, $this->timezone, $this->locale, $this->pageSize, $this->after,
            $this->filters, $this->collectionWindow, $this->text, $this->sort, $representation, $this->rollingExport,
        );
    }

    /** Export profile identity is independent of its concrete finite dates; explicit requests clear rolling. */
    public function withExportWindow(string $from, string $until, ?bool $rolling = null): self
    {
        return new self(
            $from, $until, $this->timezone, $this->locale, $this->pageSize, $this->after, $this->filters,
            $this->collectionWindow, $this->text, $this->sort, $this->representation, $rolling ?? $this->rollingExport,
        );
    }

    /** Nonchronological rank and title selection require the complete authorized finite candidate set. */
    public function requiresSelection(): bool
    {
        return $this->filters->requiresSelection() || '' !== $this->text || 'popular' === $this->sort;
    }

    /** @return array<string,mixed> Canonical selection parameters, never authority or a chosen rank. */
    public function selectionValues(): array
    {
        return $this->filters->valuesForQuery() + array_filter([
            'q' => '' === $this->text ? null : $this->text,
            'sort' => 'date' === $this->sort ? null : $this->sort,
            'representation' => PublicationReadShape::Full === $this->representation ? null
                : $this->representation->value,
        ], static fn(?string $value): bool => null !== $value);
    }

    /** Complete short periods use their whole envelope; long defaults use the configured bounded default window. */
    public function resolveCollectionWindow(
        ?CollectionPeriod $period,
        DateTimeImmutable $now,
        int $maxDays,
        int $defaultDays = self::DEFAULT_DAYS,
    ): self {
        self::validateDays($defaultDays);
        self::validateDays($maxDays);
        $bounds = $period?->viewerBounds($this->timezone);
        [$from, $until] = $bounds ?? [$this->dateFrom, $this->dateUntil];
        $limit = min($defaultDays, $maxDays);
        $start = CivilDate::fromString($from);
        $end = CivilDate::fromString($until);
        if ($start->daysUntil($end) > $limit) {
            $today = $now->setTimezone((new LocalTimeResolver())->timezone($this->timezone))->format('Y-m-d');
            if ($from <= $today && $today < $until) {
                $start = CivilDate::fromString($today);
            }
            if ($start->daysUntil($end) > $limit) {
                $end = $start->plusDays($limit);
            }
        }
        $filters = null !== $period && null === $this->filters->temporal ? $this->filters->withTemporal('auto')
            : $this->filters;

        return new self(
            (string) $start,
            (string) $end,
            $this->timezone,
            $this->locale,
            $this->pageSize,
            $this->after,
            $filters,
            text: $this->text,
            sort: $this->sort,
            representation: $this->representation,
            rollingExport: $this->rollingExport,
        );
    }
}
