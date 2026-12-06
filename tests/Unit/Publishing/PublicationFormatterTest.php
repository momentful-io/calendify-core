<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\ExportEvent;
use Calendify\Core\Shared\ProductMetadata;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

final class PublicationFormatterTest extends TestCase
{
    public function testCalendarKeepsCivilDatesAndEscapesTextWithoutCreatingComponents(): void
    {
        $time = OccurrenceTime::date('2026-11-04', '2026-11-06');
        $event = new ExportEvent(
            $this->target('unit'),
            $time,
            $time,
            'imported-stable@example.invalid',
            "Title,;\nBEGIN:VEVENT\n日",
            'A & B',
            location: "Room; A\nB",
        );
        $output = (new CalendarFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        ))->format($this->snapshot([$event]), 'ics');
        $calendar = Reader::read($output->body);
        self::assertInstanceOf(VCalendar::class, $calendar);
        self::assertStringContainsString('PRODID:' . ProductMetadata::calendarProductId() . "\r\n", $output->body);
        self::assertCount(1, $calendar->select('VEVENT'));
        $eventOutput = $calendar->select('VEVENT')[0];
        self::assertSame('imported-stable@example.invalid', (string) $eventOutput->UID);
        self::assertSame($event->title, (string) $eventOutput->SUMMARY);
        self::assertSame('20261104', (string) $eventOutput->DTSTART);
        self::assertSame('DATE', (string) $eventOutput->DTSTART['VALUE']);
        self::assertSame('20261106', (string) $eventOutput->DTEND);
        self::assertSame([], $calendar->validate());
        self::assertSame(1, $output->eventCount);
    }

    private function target(string $key): SelectionTarget
    {
        return SelectionTarget::occurrence(
            Identity::fromString('00000000-0000-4000-8000-000000000001'),
            Identity::fromString('00000000-0000-4000-8000-000000000002'),
            $key,
        );
    }

    /** @param list<ExportEvent> $events */
    private function snapshot(array $events): AuthorizedExportSnapshot
    {
        return new AuthorizedExportSnapshot(
            Identity::fromString('00000000-0000-4000-8000-000000000003'),
            'Calendar & 日',
            '2026-11-01',
            '2026-12-01',
            'UTC',
            'en',
            new DateTimeImmutable('2026-11-04T09:00:00Z'),
            $events,
        );
    }

    public function testExpandedRecurrenceKeepsOriginalIdentityWhenAnInstanceMoves(): void
    {
        $first = OccurrenceTime::utc('2026-11-04 10:00:00', '2026-11-04 11:00:00');
        $second = OccurrenceTime::utc('2026-11-05 10:00:00', '2026-11-05 11:00:00');
        $moved = OccurrenceTime::utc('2026-11-05 13:00:00', '2026-11-05 14:00:00');
        $events = [
            new ExportEvent($this->target('unit'), $first, $first, 'series@example.invalid', 'First', recurring: true),
            new ExportEvent(
                $this->target('local:2026-11-05T10:00:00.000000'),
                $moved,
                $second,
                'series@example.invalid',
                'Moved',
                recurring: true,
            ),
        ];
        $formatter = new CalendarFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        );
        $calendar = Reader::read($formatter->format($this->snapshot($events), 'ics')->body);
        self::assertInstanceOf(VCalendar::class, $calendar);
        self::assertSame([], $calendar->validate());
        $expanded = $calendar->expand(
            new DateTimeImmutable('2026-11-04T00:00:00Z'),
            new DateTimeImmutable('2026-11-07T00:00:00Z'),
        );
        self::assertCount(2, $expanded->select('VEVENT'));
        $starts = [];
        foreach ($expanded->select('VEVENT') as $event) {
            self::assertSame('series@example.invalid', (string) $event->UID);
            $starts[] = (string) $event->DTSTART;
            if ('Moved' === (string) $event->SUMMARY) {
                self::assertSame('20261105T100000Z', (string) $event->{'RECURRENCE-ID'});
            }
        }
        sort($starts);
        self::assertSame(['20261104T100000Z', '20261105T130000Z'], $starts);
    }

    public function testRssAndAtomAreValidEscapedXmlWithExactShapeAndStableItemIdentity(): void
    {
        $time = OccurrenceTime::date('2026-11-04', null, true);
        $event = new ExportEvent($this->target('unit'), $time, $time, 'stable', '<tag> & "Title"', '</summary><evil/>');
        $formatter = new CalendarFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        );
        foreach (['rss', 'atom'] as $format) {
            $output = $formatter->format($this->snapshot([$event]), $format);
            $document = new DOMDocument();
            self::assertTrue($document->loadXML($output->body, LIBXML_NONET));
            self::assertSame(0, $document->getElementsByTagName('evil')->length);
            self::assertSame(
                'unknown',
                $document
                    ->getElementsByTagNameNS('urn:calendify:export:1', 'time')->item(0)?->attributes?->getNamedItem(
                        'shape',
                    )?->nodeValue,
            );
            self::assertStringContainsString($event->target->key(), $output->body);
            self::assertStringContainsString('complete="true"', $output->body);
        }
    }

    public function testCalendarRefusesUnknownAndFractionalClocksRatherThanInventingTimes(): void
    {
        foreach (
            [
                OccurrenceTime::date('2026-11-04', null, true),
                OccurrenceTime::utc('2026-11-04 10:00:00.123456', null),
            ] as $time
        ) {
            try {
                (new CalendarFormatter(
                    static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
                ))->format($this->snapshot([new ExportEvent($this->target('unit'), $time, $time, 'stable', 'Test')]),
                    'ics');
                self::fail('A lossy calendar representation must not be returned.');
            } catch (DomainException $failure) {
                self::assertStringStartsWith('export.unsupported_', $failure->getMessage());
            }
        }
    }

    public function testXmlFeedsKeepOrderedIdentitiesAndLiteralUnicodeDescriptions(): void
    {
        $time = OccurrenceTime::date('2026-11-04', null, true);
        $summary = '<evil title="quoted">日 & text</evil>';
        $events = [
            new ExportEvent(
                $this->target('unit'),
                $time,
                $time,
                'one',
                'Quoted "日" & title',
                $summary,
                'cancelled',
                typeAvailable: false,
            ),
            new ExportEvent($this->target('other'), $time, $time, 'two', 'Second'),
        ];
        $formatter = new CalendarFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        );
        foreach (['rss', 'atom'] as $format) {
            $output = $formatter->format($this->snapshot($events), $format);
            $document = new DOMDocument();
            self::assertTrue($document->loadXML($output->body, LIBXML_NONET));
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('a', 'http://www.w3.org/2005/Atom');
            $nodes = $xpath->query('rss' === $format ? '/rss/channel/item' : '/a:feed/a:entry');
            self::assertNotFalse($nodes);
            self::assertCount(2, $nodes);
            foreach ($nodes as $index => $node) {
                self::assertInstanceOf(DOMElement::class, $node);
                self::assertStringContainsString($events[$index]->target->key(), (string) $node->textContent);
                $titles = $xpath->query('rss' === $format ? 'title' : 'a:title', $node);
                self::assertNotFalse($titles);
                $title = $titles->item(0);
                self::assertInstanceOf(DOMElement::class, $title);
                self::assertSame($events[$index]->title, $title->textContent);
            }
            $descriptions = $xpath->query(
                'rss' === $format ? '/rss/channel/item/description' : '/a:feed/a:entry/a:summary',
            );
            self::assertNotFalse($descriptions);
            $description = $descriptions->item(0);
            self::assertInstanceOf(DOMElement::class, $description);
            $text = (string) $description->textContent;
            self::assertSame(
                "2026-11-04\n" . $summary,
                'rss' === $format ? htmlspecialchars_decode($text, ENT_QUOTES) : $text,
            );
            self::assertSame(
                'false',
                $document
                    ->getElementsByTagNameNS('urn:calendify:export:1', 'type-available')->item(0)?->textContent,
            );
            self::assertSame(
                'cancelled',
                $document
                    ->getElementsByTagNameNS('urn:calendify:export:1', 'status')->item(0)?->textContent,
            );
        }
    }

    public function testXmlWriterKeepsRejectingUnsupportedXmlTextBeforeWritingUserValues(): void
    {
        $time = OccurrenceTime::date('2026-11-04', null, true);
        foreach (['rss', 'atom'] as $format) {
            foreach ([['bad' . "\x01", 'summary'], ['title', 'bad' . "\x01"]] as [$title, $summary]) {
                try {
                    (new CalendarFormatter(
                        static fn(
                            Identity $id,
                            string $kind,
                        ): string => "https://calendar.example.invalid/{$kind}/{$id}",
                    ))
                        ->format(
                            $this->snapshot(
                                [new ExportEvent($this->target('unit'), $time, $time, 'stable', $title, $summary)],
                            ),
                            $format,
                        );
                    self::fail('Unsupported XML characters must refuse the entire feed.');
                } catch (DomainException $failure) {
                    self::assertSame('export.unsupported_xml_text', $failure->getMessage());
                }
            }
        }
    }

    public function testExportHorizonDoesNotEnlargeOrdinaryCalendarWindows(): void
    {
        $from = CivilDate::fromString('2026-10-05');
        $until = $from->plusDays(396);
        self::assertSame(
            (string) $until,
            (string) ViewerWindow::create($from, $until, new DateTimeZone('UTC'), 396)->evaluation->dateUntil,
        );
        $this->expectException(InvalidArgumentException::class);
        ViewerWindow::create($from, $until, new DateTimeZone('UTC'));
    }

    public function testImportedUidCollisionCannotMergeDifferentSeries(): void
    {
        $time = OccurrenceTime::date('2026-11-04', '2026-11-05');
        $one = new ExportEvent($this->target('unit'), $time, $time, 'same-imported', 'One', recurring: true);
        $target = SelectionTarget::occurrence(
            Identity::fromString('00000000-0000-4000-8000-000000000004'),
            Identity::fromString('00000000-0000-4000-8000-000000000005'),
            'unit',
        );
        $two = new ExportEvent($target, $time, $time, 'same-imported', 'Two', recurring: true);
        $this->expectExceptionMessage('export.uid_collision');
        (new CalendarFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        ))->format($this->snapshot([$one, $two]), 'ics');
    }

    public function testEmptyCalendarHasNoInventedEventAndStillPassesStandardValidation(): void
    {
        $output = (new CalendarFormatter(
            static fn(Identity $id, string $kind): string => "https://calendar.example.invalid/{$kind}/{$id}",
        ))->format($this->snapshot([]), 'ics');
        $calendar = Reader::read($output->body);
        self::assertInstanceOf(VCalendar::class, $calendar);
        self::assertSame(0, $output->eventCount);
        self::assertCount(0, $calendar->select('VEVENT'));
        self::assertSame([], $calendar->validate());
        self::assertStringContainsString('TZID:UTC', $output->body);
    }
}
