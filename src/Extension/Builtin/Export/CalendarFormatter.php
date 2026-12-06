<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Export;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\ExportEvent;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Shared\ProductMetadata;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Node;
use XMLWriter;

/** Format complete finite authorized snapshots as iCalendar, RSS or Atom. Recurrence evaluation and authorization precede formatting.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class CalendarFormatter implements PublicationFormatter
{
    /** Trusted adapter URLs; Core does not prescribe a reference UI's routes.
     * @param Closure(Identity, string): string $links
     */
    public function __construct(private Closure $links, private int $groupAbove = 1500)
    {
        if ($groupAbove < 0) {
            throw new InvalidInput('export.invalid_group_threshold');
        }
    }

    public function formats(): array
    {
        return [
            'ics' => 'text/calendar; charset=utf-8',
            'rss' => 'application/rss+xml; charset=utf-8',
            'atom' => 'application/atom+xml; charset=utf-8',
        ];
    }

    public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
    {
        [$body, $media] = match ($format) {
            'ics' => [$this->icalendar($snapshot), 'text/calendar; charset=utf-8'],
            'rss' => [$this->feed($snapshot, false), 'application/rss+xml; charset=utf-8'],
            'atom' => [$this->feed($snapshot, true), 'application/atom+xml; charset=utf-8'],
            default => throw new InvalidInput('export.unsupported_format'),
        };

        return new FormattedPublication(
            $body,
            $media,
            $format,
            $snapshot->dateFrom,
            $snapshot->dateUntil,
            \count($snapshot->events),
        );
    }

    private function icalendar(AuthorizedExportSnapshot $snapshot): string
    {
        $calendar = new VCalendar([
            'PRODID' => ProductMetadata::calendarProductId(),
            'CALSCALE' => 'GREGORIAN',
            'X-WR-CALNAME' => $snapshot->title,
            'X-CALENDIFY-HORIZON-FROM' => $snapshot->dateFrom,
            'X-CALENDIFY-HORIZON-UNTIL' => $snapshot->dateUntil,
            'X-CALENDIFY-COMPLETE' => 'TRUE',
        ]);
        $groups = $this->groups($snapshot->events);
        if (\count($snapshot->events) > $this->groupAbove) {
            return $this->grouped($calendar, $groups, $snapshot->generatedAt);
        }
        foreach ($groups as $events) {
            $this->appendGroup($calendar, $events, $snapshot->generatedAt);
        }

        if ([] === $snapshot->events) {
            // Preserve a valid calendar with zero appointments: UTC is the export clock,
            // and a real timezone component satisfies RFC5545 without a dummy event.
            $calendar->add('VTIMEZONE', [
                'TZID' => 'UTC',
                'STANDARD' => [
                    'DTSTART' => '19700101T000000',
                    'TZOFFSETFROM' => '+0000',
                    'TZOFFSETTO' => '+0000',
                ],
            ]);
        }
        if ([] !== $calendar->validate()) {
            throw new OperationFailed(
                'export.invalid_icalendar',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        try {
            return $calendar->serialize();
        } finally {
            $calendar->destroy();
        }
    }

    /** @param list<ExportEvent> $events
     * @return array<string,non-empty-list<ExportEvent>>
     */
    private function groups(array $events): array
    {
        $groups = [];
        $owners = [];
        foreach ($events as $item) {
            $key = 'u' . $item->uid;
            $owner = [
                (string) $item->target->publication,
                (string) $item->target->series,
                (string) $item->target->run,
                (string) $item->target->path,
            ];
            $owners[$key] ??= $owner;
            if ($owners[$key] !== $owner) {
                throw new OperationFailed(
                    'export.uid_collision',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $groups[$key][] = $item;
        }

        return $groups;
    }

    /** Retain standard Sabre mapping/validation and a complete buffer, releasing each serialized master/instance tree.
     * @param VCalendar<Node> $calendar
     * @param array<string,non-empty-list<ExportEvent>> $groups
     */
    private function grouped(VCalendar $calendar, array $groups, DateTimeImmutable $generatedAt): string
    {
        $end = "END:VCALENDAR\r\n";
        $envelope = $calendar->serialize();
        if (!str_ends_with($envelope, $end)) {
            throw new OperationFailed(
                'export.invalid_icalendar',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $header = substr($envelope, 0, -\strlen($end));
        $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        if (false === $stream) {
            throw new EnvironmentFailure('export.buffer_unavailable');
        }
        try {
            $this->write($stream, $header);
            foreach ($groups as $events) {
                if (!$events[0]->recurring) {
                    $this->appendGroup($calendar, $events, $generatedAt);
                    $this->writeGroup($stream, $calendar, $header, $end);
                    continue;
                }
                $this->appendMaster($calendar, $events, $generatedAt);
                $this->writeGroup($stream, $calendar, $header, $end);
                foreach ($events as $item) {
                    $this->appendInstance($calendar, $item, $generatedAt);
                    $this->writeGroup($stream, $calendar, $header, $end);
                }
            }
            $this->write($stream, $end);
            if (!rewind($stream) || false === ($body = stream_get_contents($stream))) {
                throw new EnvironmentFailure('export.buffer_unavailable');
            }

            return $body;
        } finally {
            $calendar->destroy();
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private function write($stream, string $value): void
    {
        if (\strlen($value) !== fwrite($stream, $value)) {
            throw new EnvironmentFailure('export.buffer_unavailable');
        }
    }

    /** @param VCalendar<Node> $calendar
     * @param non-empty-list<ExportEvent> $events
     */
    private function appendGroup(VCalendar $calendar, array $events, DateTimeImmutable $generatedAt): void
    {
        $first = $events[0];
        if (!$first->recurring) {
            if (1 !== \count($events)) {
                throw new OperationFailed(
                    'export.uid_collision',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $this->event($calendar, $first, $generatedAt, $first->time);

            return;
        }
        $this->appendMaster($calendar, $events, $generatedAt);
        foreach ($events as $item) {
            $this->appendInstance($calendar, $item, $generatedAt);
        }
    }

    /** @param VCalendar<Node> $calendar
     * @return VEvent<Node>
     */
    private function event(
        VCalendar $calendar,
        ExportEvent $item,
        DateTimeImmutable $stamp,
        OccurrenceTime $time,
    ): VEvent {
        $event = $calendar->add('VEVENT', [
            'UID' => $item->uid,
            'DTSTAMP' => $stamp,
            'SUMMARY' => $item->title,
            'DESCRIPTION' => $item->description ?? '',
            'URL' => $this->link($item),
            'X-CALENDIFY-TARGET' => $item->target->key(),
        ]);
        if (!$event instanceof VEvent) {
            throw new LogicException('export.invalid_calendar_component');
        }
        if (null !== $item->updatedAt) {
            $event->add('LAST-MODIFIED', $item->updatedAt);
        }
        [$value, $parameters] = $this->start($time);
        $event->add('DTSTART', $value, $parameters);
        $end = 'zoned' === $time->shape ? $time->endUtc : $time->endDate;
        if (null !== $end) {
            $event->add(
                'DTEND',
                'zoned' === $time->shape ? $this->instant($end) : str_replace('-', '', $end),
                $parameters,
            );
        }
        if (null !== $item->location) {
            $event->add('LOCATION', $item->location);
        }
        if (!$item->typeAvailable) {
            $event->add('X-CALENDIFY-TYPE-AVAILABLE', 'FALSE');
        }
        if (null !== $item->status) {
            $event->add('X-CALENDIFY-EVENT-STATUS', $item->status);
            $event->add(
                'STATUS',
                match ($item->status) {
                    'scheduled', 'rescheduled', 'movedOnline', 'confirmed' => 'CONFIRMED',
                    'tentative', 'postponed' => 'TENTATIVE',
                    'cancelled' => 'CANCELLED',
                    default => throw new OperationFailed(
                        'export.unsupported_event_status',
                        failureKind: FailureKind::Unavailable,
                        failureCode: 'capability.unavailable',
                    ),
                },
            );
        }

        return $event;
    }

    private function link(ExportEvent $event): string
    {
        return $this->url($event->target->publication, 'content');
    }

    private function url(Identity $identity, string $kind): string
    {
        $value = ($this->links)($identity, $kind);
        $parts = parse_url($value);
        if (false === $parts || 'https' !== ($parts['scheme'] ?? null) || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('/[\x00-\x20]/', $value)) {
            throw new InvalidInput('export.invalid_public_url');
        }

        return $value;
    }

    /** @return array{string,array<string,string>} */
    private function start(OccurrenceTime $time): array
    {
        return match ($time->shape) {
            'date' => [str_replace('-', '', (string) $time->startDate), ['VALUE' => 'DATE']],
            'zoned' => [$this->instant((string) $time->startUtc), []],
            default => throw new OperationFailed(
                'export.unsupported_unknown_clock',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            ),
        };
    }

    private function instant(string $value): string
    {
        if ('000000' !== substr($value, -6)) {
            throw new OperationFailed(
                'export.unsupported_fractional_clock',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Ymd\THis\Z');
    }

    /** @param VCalendar<Node> $calendar
     * @param non-empty-list<ExportEvent> $events
     */
    private function appendMaster(VCalendar $calendar, array $events, DateTimeImmutable $generatedAt): void
    {
        $first = $events[0];
        $master = $this->event($calendar, $first, $generatedAt, $first->original);
        foreach (array_slice($events, 1) as $item) {
            [$value, $parameters] = $this->start($item->original);
            $master->add('RDATE', $value, $parameters);
        }
    }

    /** @param VCalendar<Node> $calendar */
    private function appendInstance(VCalendar $calendar, ExportEvent $item, DateTimeImmutable $generatedAt): void
    {
        $event = $this->event($calendar, $item, $generatedAt, $item->time);
        [$value, $parameters] = $this->start($item->original);
        $event->add('RECURRENCE-ID', $value, $parameters);
    }

    /** @param resource $stream
     * @param VCalendar<Node> $calendar
     */
    private function writeGroup($stream, VCalendar $calendar, string $header, string $end): void
    {
        if ([] !== $calendar->validate()) {
            throw new OperationFailed(
                'export.invalid_icalendar',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $part = $calendar->serialize();
        if (!str_starts_with($part, $header) || !str_ends_with($part, $end)) {
            throw new OperationFailed(
                'export.invalid_icalendar',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $this->write($stream, substr($part, \strlen($header), -\strlen($end)));
        foreach ($calendar->select('VEVENT') as $event) {
            $calendar->remove($event);
            $event->destroy();
        }
    }

    private function feed(AuthorizedExportSnapshot $snapshot, bool $atom): string
    {
        $stamp = $snapshot->updatedAt ?? $snapshot->generatedAt;
        foreach ($snapshot->events as $event) {
            $stamp = max($stamp, $event->updatedAt ?? $snapshot->generatedAt);
        }
        $stamp = $stamp->setTimezone(new DateTimeZone('UTC'));
        $stream = fopen('php://memory', 'w+b');
        if (false === $stream) {
            throw new EnvironmentFailure('export.stream_unavailable');
        }
        try {
            $writer = XMLWriter::toStream($stream);
            $written = 0;
            $this->feedHeader($writer, $snapshot, $atom, $stamp);
            $this->flushFeed($writer, $stream, $written);
            foreach ($snapshot->events as $item) {
                $this->feedEntry($writer, $item, $atom, $stamp);
                $this->flushFeed($writer, $stream, $written);
            }
            $writer->endElement();
            if (!$atom) {
                $writer->endElement();
            }
            $writer->endDocument();
            $this->flushFeed($writer, $stream, $written);
            rewind($stream);

            return stream_get_contents($stream) ?: throw new EnvironmentFailure('export.stream_unavailable');
        } finally {
            unset($writer);
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function feedHeader(
        XMLWriter $writer,
        AuthorizedExportSnapshot $snapshot,
        bool $atom,
        DateTimeImmutable $stamp,
    ): void {
        $url = $this->url($snapshot->source, $snapshot->sourceKind);
        $this->validateXml($snapshot->title);
        $this->validateXml($url);
        $writer->startDocument('1.0', 'UTF-8');
        if ($atom) {
            $writer->startElementNs(null, 'feed', 'http://www.w3.org/2005/Atom');
            $writer->writeElement('id', 'urn:uuid:' . $snapshot->source);
            $writer->writeElement('title', $snapshot->title);
            $writer->writeElement('updated', $stamp->format(DATE_ATOM));
            $writer->startElement('link');
            $writer->writeAttribute('href', $url);
            $writer->endElement();
            $writer->startElement('author');
            $writer->writeElement('name', 'Calendify');
            $writer->endElement();
        } else {
            $writer->startElement('rss');
            $writer->writeAttribute('version', '2.0');
            $writer->startElement('channel');
            $writer->writeElement('title', $snapshot->title);
            $writer->writeElement('link', $url);
            $writer->writeElement('description', $snapshot->title);
            $writer->writeElement('lastBuildDate', $stamp->format(DATE_RSS));
        }
        $writer->startElementNs('calendify', 'horizon', 'urn:calendify:export:1');
        $writer->writeAttribute('from', $snapshot->dateFrom);
        $writer->writeAttribute('until', $snapshot->dateUntil);
        $writer->writeAttribute('complete', 'true');
        $writer->endElement();
    }

    private function validateXml(string $value): void
    {
        if (!preg_match('/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/u', $value)) {
            throw new OperationFailed(
                'export.unsupported_xml_text',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    /** @param resource $stream Local memory only; no partial document is returned to a consumer. */
    private function flushFeed(XMLWriter $writer, $stream, int &$written): void
    {
        $writer->flush();
        $position = ftell($stream);
        if (false === $position || $position < $written) {
            throw new EnvironmentFailure('export.stream_unavailable');
        }
        $written = $position;
    }

    private function feedEntry(XMLWriter $writer, ExportEvent $item, bool $atom, DateTimeImmutable $stamp): void
    {
        $key = $item->target->key();
        $link = $this->link($item);
        $this->validateXml($item->title);
        $this->validateXml($link);
        $this->validateXml($item->description ?? '');
        $writer->startElement($atom ? 'entry' : 'item');
        $writer->startElement($atom ? 'id' : 'guid');
        if (!$atom) {
            $writer->writeAttribute('isPermaLink', 'false');
        }
        $writer->text('urn:calendify:occurrence:');
        $writer->text($key);
        $writer->endElement();
        $writer->writeElement('title', $item->title);
        if ($atom) {
            $updated = ($item->updatedAt ?? $stamp)->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
            $writer->writeElement('updated', $updated);
            $writer->startElement('link');
            $writer->writeAttribute('href', $link);
            $writer->endElement();
        } else {
            $writer->writeElement('link', $link);
        }
        $this->feedSummary($writer, $item, $atom);
        $this->feedMetadata($writer, $item);
        $writer->endElement();
    }

    private function feedSummary(XMLWriter $writer, ExportEvent $item, bool $atom): void
    {
        $writer->startElement($atom ? 'summary' : 'description');
        if ($atom) {
            $writer->writeAttribute('type', 'text');
        }
        $time = $item->time;
        $writer->text($time->startUtc ?? (string) $time->startDate);
        $writer->text('zoned' === $time->shape ? " UTC\n" : "\n");
        $summary = $item->description ?? '';
        if (!$atom && '' !== $summary) {
            // Preserve plain text even when an RSS reader interprets the decoded description as HTML.
            $summary = htmlspecialchars($summary, ENT_QUOTES, 'UTF-8');
        }
        $writer->text($summary);
        $writer->endElement();
    }

    private function feedMetadata(XMLWriter $writer, ExportEvent $item): void
    {
        $time = $item->time;
        $writer->startElementNs('calendify', 'time', 'urn:calendify:export:1');
        $writer->writeAttribute('shape', $time->shape);
        $writer->writeAttribute('start', $time->startUtc ?? (string) $time->startDate);
        $end = $time->endUtc ?? $time->endDate;
        if (null !== $end) {
            $writer->writeAttribute('end', $end);
        }
        $writer->endElement();
        if (!$item->typeAvailable) {
            $writer->writeElementNs('calendify', 'type-available', 'urn:calendify:export:1', 'false');
        }
        if (null !== $item->status) {
            $this->validateXml($item->status);
            $writer->writeElementNs('calendify', 'status', 'urn:calendify:export:1', $item->status);
        }
        if (null !== $item->location) {
            $this->validateXml($item->location);
            $writer->writeElementNs('calendify', 'location', 'urn:calendify:export:1', $item->location);
        }
    }
}
