<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use PHPUnit\Framework\TestCase;

final class CollectionTimePolicyTest extends TestCase
{
    public function testContextClockUsesTheExistingWallAndFoldRulesOnce(): void
    {
        $relative = RelativeTimeDefinition::zoned(1, '02:30:00', 3600, 'wall', FoldPolicy::Earlier);
        $fixed = $relative->resolveFixed(CivilDate::fromString('2026-10-24'), 'Europe/Berlin');
        self::assertSame('zoned', $fixed->columns()['shape']);
        self::assertSame('2026-10-25 00:30:00.000000', $fixed->columns()['start_utc']);
        self::assertSame('2026-10-25 02:30:00.000000', $fixed->columns()['end_utc']);
        self::assertSame('2026-10-25 03:30:00.000000', $fixed->columns()['local_end']);
    }

    public function testDateContextRetainsCivilBoundsWithoutInventingAnInstant(): void
    {
        $fixed = RelativeTimeDefinition::date(1, 2)->resolveFixed(CivilDate::fromString('2026-10-24'), 'UTC');
        self::assertSame('2026-10-25', $fixed->columns()['start_date']);
        self::assertSame('2026-10-27', $fixed->columns()['end_date']);
        self::assertArrayNotHasKey('start_utc', $fixed->columns());
    }

    public function testSkippedGapCannotBecomeAStoredFixedSession(): void
    {
        $this->expectExceptionMessage('time.context_occurrence_unavailable');
        RelativeTimeDefinition::zoned(0, '02:30:00', 3600, gap: 'skip')->resolveFixed(
            CivilDate::fromString('2026-03-29'),
            'Europe/Berlin',
        );
    }

    public function testTemporalCollectionPolicyIsNotAnExtraContentPayloadHandler(): void
    {
        $source = new TypeDefinition(
            'example.source',
            PublicationKind::Entry,
            'urn:example:source:1',
            'event.create',
            'event.manage',
            'event.publish',
        );
        $container = new TypeDefinition(
            'example.clock_collection',
            PublicationKind::Collection,
            'urn:example:clock:1',
            'collection.create',
            'calendar.manage',
            'collection.publish',
            contextType: $source->key,
            resolveRelativeFromContext: true,
            derivePeriodFromMembers: true,
        );
        self::assertTrue($source->acceptsCreationContext($container));
        self::assertTrue($container->derivePeriodFromMembers);
        $this->expectExceptionMessage('type.invalid_collection_time_capability');
        new TypeDefinition(
            'example.invalid',
            PublicationKind::Entry,
            'urn:example:invalid:1',
            'event.create',
            'event.manage',
            'event.publish',
            derivePeriodFromMembers: true,
        );
    }
}
