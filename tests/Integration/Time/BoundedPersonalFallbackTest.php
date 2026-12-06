<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Time;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Tests\Fixtures\Personal\RelativeRunScenario;
use Calendify\Core\Tests\Fixtures\Publishing\StartableType;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\PreparedFixedProvider;
use PHPUnit\Framework\TestCase;

final class BoundedPersonalFallbackTest extends TestCase
{
    public function testCacheLossTraversesWideNestedRepeatedPathsAndReauthorizesContinuation(): void
    {
        $fixture = new RelativeRunScenario();
        $s = $fixture->source;
        $branch = $s->base->calendar('wide-branch')->id;
        $deep = $s->base->calendar('deeper-branch')->id;
        $private = $s->base->calendar('private-branch')->id;
        $s->base->connection->update('publication', ['visibility' => 'private'], ['id' => $s->base->internal($private)],
        );
        $edge = $fixture->place($s->root, $branch);
        $fixture->place($s->root, $private);
        $fixture->place($private, $s->event);
        $firstLeaf = null;
        for ($index = 0; $index < 600; ++$index) {
            $leaf = $fixture->place($branch, $s->event);
            $firstLeaf ??= $leaf;
        }
        $fixture->place($branch, $deep, 1);
        $fixture->place($deep, $s->event, 1);
        $run = $s->run($s->alice, anchor: '2026-11-01', zone: 'UTC');
        $s->run($s->alice, anchor: '2026-11-02', zone: 'UTC');
        $s->mark(
            $s->alice,
            'ignore',
            SelectionTarget::personal(
                $s->event,
                $s->series,
                'unit',
                $run,
                PlacementPath::fromString($edge . '/' . $firstLeaf),
            ),
        );
        $key = str_repeat('synthetic-bounded-personal-', 3);
        $encode = new CalendarPageEncoder();
        $results = [];
        $firstCursor = null;
        foreach ([true, false] as $reference) {
            foreach (
                [
                    'cache_evaluation_coverage',
                    'cache_occurrence',
                    'cache_collection_order',
                    'cache_collection_read_metadata',
                ] as $table
            ) {
                $s->base->connection->executeStatement('DELETE FROM ' . $table);
            }
            $connection = SyntheticDatabase::withClassificationCache(
                $s->base->connection,
                $reference ? ClassificationCacheMode::RebuildOnly : ClassificationCacheMode::OnWrite,
            );
            $connection = SyntheticDatabase::withReadPolicy($connection, new ReadPolicy());
            $reader = (new CoreServices(
                $connection, $s->base->accounts->clock,
                [new EventType(), new CalendarType(), new StartableType()],
                [$reference ? new PreparedFixedProvider() : new FixedRuleProvider(), $fixture->provider],
            ))->personalStreamReader($key);
            $items = [];
            $cursor = null;
            do {
                $page = $reader->read(
                    $s->alice,
                    new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100, after: $cursor),
                );
                if (!$reference && null === $cursor) {
                    $firstCursor = $page->nextCursor;
                }
                $wire = json_decode($encode->encode($page), true, flags: JSON_THROW_ON_ERROR);
                array_push($items, ...$wire['items']);
                self::assertLessThanOrEqual(
                    1203,
                    count($items),
                    'Repeated paths and run identities must neither disappear nor loop across pages.',
                );
                $cursor = $page->nextCursor;
            } while (null !== $cursor);
            $results[] = $items;
            if (!$reference) {
                $s->base->connection->update(
                    'publication',
                    ['visibility' => 'private'],
                    ['id' => $s->base->internal($s->root)],
                );
                self::assertNotNull($firstCursor);
                self::assertSame([],
                    $reader->read(
                        $s->alice,
                        new OccurrenceQuery('2026-11-01', '2026-11-08', pageSize: 100, after: $firstCursor),
                    )->items);
            }
            $connection->close();
        }
        self::assertCount(1203, $results[0]);
        self::assertSame($results[0], $results[1]);
        $s->base->connection->close();
    }
}
