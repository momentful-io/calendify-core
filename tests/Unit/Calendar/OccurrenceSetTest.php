<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Time\OccurrenceSet;
use PHPUnit\Framework\TestCase;

final class OccurrenceSetTest extends TestCase
{
    public function testRepeatedReasonsDeduplicateButDistinctRunsAndPlacementsStayDistinct(): void
    {
        $content = Identity::create();
        $series = Identity::create();
        $run = Identity::create();
        $path = PlacementPath::fromString((string) Identity::create());
        $time = OccurrenceTime::date('2026-11-01', '2026-11-02');
        $public = new TemporalOccurrence(SelectionTarget::occurrence($content, $series, 'unit'), $time);
        $personal = new TemporalOccurrence(SelectionTarget::personal($content, $series, 'unit', $run, $path), $time);
        $set = new OccurrenceSet();
        $set->add([
            $public,
            $public,
            $personal,
            $personal,
            new TemporalOccurrence(
                SelectionTarget::personal($content, $series, 'unit', Identity::create(), $path),
                $time,
            ),
            new TemporalOccurrence(
                SelectionTarget::personal(
                    $content,
                    $series,
                    'unit',
                    $run,
                    PlacementPath::fromString((string) Identity::create()),
                ), $time,
            ),
        ]);
        self::assertCount(4, $set->values());
    }

    public function testContentIsComparedAfterAHashMatch(): void
    {
        $series = Identity::create();
        $time = OccurrenceTime::date('2026-11-01', '2026-11-02');
        $one = SelectionTarget::occurrence(Identity::create(), $series, 'unit');
        $two = SelectionTarget::occurrence(Identity::create(), $series, 'unit');
        self::assertSame($one->digest(), $two->digest());
        $this->expectExceptionMessage('selection.hash_collision');
        (new OccurrenceSet())->add([new TemporalOccurrence($one, $time), new TemporalOccurrence($two, $time)]);
    }

    public function testConflictingTimeForOneFullIdentityNeverOverwritesEarlierTruth(): void
    {
        $target = SelectionTarget::occurrence(Identity::create(), Identity::create(), 'unit');
        $set = new OccurrenceSet();
        $set->add([new TemporalOccurrence($target, OccurrenceTime::date('2026-11-01', '2026-11-02'))]);
        $this->expectExceptionMessage('reader.conflicting_occurrence');
        $set->add([new TemporalOccurrence($target, OccurrenceTime::date('2026-11-02', '2026-11-03'))]);
    }
}
