<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder as CalendarPageEncoder;
use Calendify\Core\Tests\Fixtures\Personal\RelativeRunScenario;
use Calendify\Core\Tests\Fixtures\Publishing\StartableType;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Time\PreparedFixedProvider;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

final class PersonalFallbackFrontierTest extends TestCase
{
    public function testCompletePagingRetainsOverlapsAndExceptionsAcrossDistinctRunRoots(): void
    {
        $fixture = new RelativeRunScenario();
        $s = $fixture->source;
        $events = [$s->event];
        $rules = [$fixture->relative($s->event, duration: 60)];
        for ($index = 1; $index < 12; ++$index) {
            $events[$index] = $s->base->event('frontier-event-' . $index)->id;
            $shape = match ($index % 4) {
                1 => 'unknown',
                2 => 'zoned',
                default => 'date',
            };
            $days = match ($index) {
                8 => 28,
                9 => 45,
                10 => 80,
                default => $index,
            };
            $duration = match ($shape) {
                'unknown' => null,
                'zoned' => 3600,
                default => 60,
            };
            $rules[$index] = $fixture->relative($events[$index], $shape, $days, $duration);
        }
        $this->exception($fixture, $rules[9], 'unit', 'move');
        $this->exception($fixture, $rules[10], 'included:frontier', 'include');
        $s->mark($s->alice, 'ignore', SelectionTarget::publication($events[3]));
        for ($index = 0; $index < 24; ++$index) {
            $root = 0 === $index ? $s->root : $s->base->calendar('frontier-programme-' . $index)->id;
            $s->base->connection->update(
                'publication',
                ['type_key' => 'example.programme'],
                ['id' => $s->base->internal($root)],
            );
            $s->base->connection->update(
                'collection',
                ['settings' => '{"schema":"urn:example:payload:programme:1","data":{}}'],
                ['id' => $s->base->internal($root)],
            );
            foreach ($events as $entry => $event) {
                // The first root group must evaluate a full leaf batch before later roots are discovered.
                for ($placement = 0; $placement < 7; ++$placement) {
                    if (0 === $index && 0 === $entry && 0 === $placement) {
                        continue;
                    }
                    $fixture->place($root, $event, $index % 3, 9 === $index && 2 === $entry ? 1800 : null);
                }
            }
            $anchor = $index < 8 ? '2026-10-01' : (0 === $index % 2 ? '2026-11-01' : '2026-11-04');
            $zone = ['UTC', 'Europe/Berlin', 'Australia/Lord_Howe', 'Pacific/Apia'][$index % 4];
            $run = $s->run($s->alice, anchor: $anchor, zone: $zone);
            $s->base->connection->update(
                'collection_run',
                ['collection_id' => $s->base->internal($root)],
                ['id' => $s->runKey($run)],
            );
        }
        $expected = $this->complete($fixture, true);
        $actual = $this->complete($fixture, false);
        self::assertGreaterThan(1000, count($expected));
        self::assertSame($expected, $actual);
        $s->base->connection->close();
    }

    private function exception(RelativeRunScenario $fixture, Identity $rule, string $original, string $action): void
    {
        $s = $fixture->source->base;
        $ruleKey = $s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE public_uuid=?',
            [$rule->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $ruleKey,
            'original_key' => $original,
            'action' => $action,
            'replacement_shape' => 'date',
            'start_date' => '2026-11-17',
            'end_date' => '2026-11-18',
            'patch' => '{"schema":"urn:calendify:payload:occurrence-patch:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    /** @return list<array<string,mixed>> */
    private function complete(RelativeRunScenario $fixture, bool $reference): array
    {
        $s = $fixture->source;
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
        ))
            ->personalStreamReader(str_repeat('synthetic-personal-frontier-', 3));
        $encoder = new CalendarPageEncoder();
        $items = [];
        $cursor = null;
        do {
            $page = $reader->read(
                $s->alice,
                new OccurrenceQuery('2026-11-01', '2026-12-01', 'Europe/Berlin', pageSize: 100, after: $cursor),
            );
            $wire = json_decode($encoder->encode($page), true, flags: JSON_THROW_ON_ERROR);
            array_push($items, ...$wire['items']);
            self::assertLessThanOrEqual(
                2500,
                count($items),
                'Complete continuation must neither loop nor lose later roots.',
            );
            $cursor = $page->nextCursor;
        } while (null !== $cursor);
        $connection->close();

        return $items;
    }
}
