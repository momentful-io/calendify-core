<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarReadContextTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> */
    public static function changedFields(): iterable
    {
        yield 'public UUID' => ['public_uuid', Identity::fromString('00000000-0000-4000-8000-fffffffffffe')->bytes()];
        yield 'internal identity' => ['id', '2'];
        yield 'publisher' => ['publisher_id', '3'];
        yield 'kind' => ['kind', 'collection'];
        yield 'type' => ['type_key', 'calendify.schedule'];
        yield 'state' => ['state', 'draft'];
        yield 'audience' => ['visibility', 'private'];
        yield 'moderation' => ['moderation_state', 'held'];
        yield 'display revision' => ['version', '2'];
        yield 'access revision' => ['access_version', '2'];
        yield 'default language' => ['default_locale', 'de'];
        yield 'canonical schedule' => ['canonical_schedule_id', '5'];
        yield 'parent context' => ['context_content_id', '6'];
        yield 'event status' => ['event_status', 'cancelled'];
        yield 'spoken language' => ['spoken_locale', 'en'];
    }

    /** @return iterable<string, array{bool}> */
    public static function encodings(): iterable
    {
        yield 'canonical' => [false];
        yield 'compact' => [true];
    }

    public function testCanonicalEncodingRetainsItsEstablishedDigest(): void
    {
        self::assertSame(
            'e1d2bd804b0e1063dc9e4c0aa2a471560950f4765d3db6fb2c29d506a54434f4',
            $this
                ->record($this->row(), false)->digest(),
        );
    }

    /** @param array<string, string|null> $row */
    private function record(array $row, bool $compact = true): CalendarReadContext
    {
        $context = new CalendarReadContext(
            new OccurrenceMetadataQueries($this->createStub(Connection::class)),
            compact: $compact,
        );
        $context->bind(null, null);
        $context->publication($row);

        return $context;
    }

    /** @return array<string, string|null> */
    private function row(): array
    {
        return [
            'id' => '1',
            'public_uuid' => Identity::fromString('00000000-0000-4000-8000-ffffffffffff')->bytes(),
            'publisher_id' => '2',
            'kind' => 'content',
            'type_key' => 'calendify.event',
            'state' => 'published',
            'visibility' => 'public',
            'moderation_state' => 'clear',
            'version' => '1',
            'access_version' => '1',
            'default_locale' => 'en',
            'canonical_schedule_id' => null,
            'context_content_id' => null,
            'event_status' => 'scheduled',
            'spoken_locale' => null,
        ];
    }

    #[DataProvider('changedFields')]
    public function testEveryIdentityValueAndNullableDependencyRemainsBound(string $field, ?string $value): void
    {
        $row = $this->row();
        $original = $this->record($row)->digest();
        self::assertSame($original, $this->record(array_reverse($row, true))->digest());
        self::assertNotSame($original, $this->record(array_replace($row, [$field => $value]))->digest());
    }

    public function testNullEmptyAndAdjacentValueBoundariesCannotAlias(): void
    {
        $rows = [
            array_replace($this->row(), ['id' => '12', 'publisher_id' => '3']),
            array_replace($this->row(), ['id' => '1', 'publisher_id' => '23']),
            array_replace($this->row(), ['spoken_locale' => null]),
            array_replace($this->row(), ['spoken_locale' => '']),
            array_replace($this->row(), ['default_locale' => 'en', 'spoken_locale' => 'de']),
            array_replace($this->row(), ['default_locale' => 'end', 'spoken_locale' => 'e']),
        ];
        $digests = array_map(fn(array $row): string => $this->record($row)->digest(), $rows);
        self::assertCount(6, array_unique($digests));
    }

    public function testShortAndLongLengthBoundaryRetainsEveryByte(): void
    {
        $digests = [];
        foreach ([253, 254, 255, 512] as $length) {
            $digests[] = $this->record(array_replace($this->row(), ['type_key' => str_repeat('x', $length)]))->digest();
        }
        self::assertCount(4, array_unique($digests));
        self::assertNotSame(
            $this
                ->record(array_replace($this->row(), ['type_key' => str_repeat('x', 254), 'default_locale' => 'y']))
                ->digest(),
            $this
                ->record(array_replace($this->row(), ['type_key' => str_repeat('x', 253), 'default_locale' => 'xy']))
                ->digest(),
        );
    }

    public function testBinaryIdentityMetadataAndLatePublisherTrackingSurviveDeduplication(): void
    {
        $row = $this->row();
        $context = $this->record($row);
        $before = $context->digest();
        $context->publication($row, true);
        self::assertSame($before, $context->digest());
        self::assertSame(['2'], $context->publishers());
        self::assertNull($context->authority());
        self::assertSame([
            'id' => '1',
            'public_uuid' => $row['public_uuid'],
            'publisher_id' => '2',
            'kind' => 'content',
            'type_key' => 'calendify.event',
            'visibility' => 'public',
            'version' => '1',
            'access_version' => '1',
            'default_locale' => 'en',
            'event_status' => 'scheduled',
            'spoken_locale' => null,
        ],
            $context->metadata(Identity::fromBytes((string) $row['public_uuid'])));
    }
}
