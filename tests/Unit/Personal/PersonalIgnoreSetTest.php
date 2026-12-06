<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Personal;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use PHPUnit\Framework\TestCase;

final class PersonalIgnoreSetTest extends TestCase
{
    public function testContentWideIgnoreSuppressesPublicAndPersonalTargets(): void
    {
        $content = Identity::create();
        $series = Identity::create();
        $set = new PersonalIgnoreSet([SelectionTarget::publication($content)]);
        self::assertTrue($set->target(SelectionTarget::occurrence($content, $series, 'unit')));
        self::assertTrue(
            $set->target(
                SelectionTarget::personal(
                    $content,
                    $series,
                    'unit',
                    Identity::create(),
                    PlacementPath::fromString((string) Identity::create()),
                ),
            ),
        );
        self::assertFalse($set->publication(Identity::create()));
    }

    public function testExactIgnoreDoesNotBecomeASeriesOrPublicationWideIgnore(): void
    {
        $content = Identity::create();
        $series = Identity::create();
        $target = SelectionTarget::occurrence($content, $series, 'first');
        $set = new PersonalIgnoreSet([$target]);
        self::assertTrue($set->target($target));
        self::assertFalse($set->target(SelectionTarget::occurrence($content, $series, 'second')));
        self::assertFalse($set->target(SelectionTarget::publication($content)));
        // Equal logical hash input still must match the full publication/target tuple.
        self::assertFalse($set->target(SelectionTarget::occurrence(Identity::create(), $series, 'first')));
    }

    public function testPersonalIgnoreRetainsRunAndPathAndDoesNotSuppressPublicPerformance(): void
    {
        $content = Identity::create();
        $series = Identity::create();
        $run = Identity::create();
        $path = PlacementPath::fromString((string) Identity::create());
        $target = SelectionTarget::personal($content, $series, 'unit', $run, $path);
        $set = new PersonalIgnoreSet([$target]);
        self::assertTrue($set->target($target));
        self::assertFalse(
            $set->target(SelectionTarget::personal($content, $series, 'unit', Identity::create(), $path)),
        );
        self::assertFalse(
            $set->target(
                SelectionTarget::personal(
                    $content,
                    $series,
                    'unit',
                    $run,
                    PlacementPath::fromString((string) Identity::create()),
                ),
            ),
        );
        self::assertFalse($set->target(SelectionTarget::occurrence($content, $series, 'unit')));
    }
}
