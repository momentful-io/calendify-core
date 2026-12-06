<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Personal;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Publishing\StartableType;
use Calendify\Core\Tests\Fixtures\Time\RelativeTimeProvider;
use Doctrine\DBAL\ParameterType;

/** Synthetic relative-rule SQL setup; direct fixture construction is not a public writer. */
final readonly class RelativeRunScenario
{
    public PersonalSourceScenario $source;
    public TypeRegistry $types;
    public RelativeTimeProvider $provider;
    public Identity $path;

    public function __construct()
    {
        $this->source = new PersonalSourceScenario();
        $this->types = new TypeRegistry([new EventType(), new CalendarType(), new StartableType()]);
        $this->provider = new RelativeTimeProvider();
        $s = $this->source;
        $s->base->connection->update(
            'publication',
            ['type_key' => 'example.programme'],
            ['id' => $s->base->internal($s->root)],
        );
        $s->base->connection->update(
            'collection',
            ['settings' => '{"schema":"urn:example:payload:programme:1","data":{}}'],
            ['id' => $s->base->internal($s->root)],
        );
        $this->relative($s->event);
        $this->path = $this->place($s->root, $s->event);
    }

    /** @param array<string, mixed> $columns */
    public function relative(
        Identity $event,
        string $shape = 'date',
        int $days = 0,
        ?int $duration = 1,
        string $clock = '01:30:00.123456',
        array $columns = [],
    ): Identity {
        $data = 'zoned' === $shape
            ? ['shape' => $shape, 'clock' => $clock]
            : [
                'shape' => $shape,
                'durationDays' => $duration,
            ];
        $s = $this->source->base;
        $s->connection->update('time_rule', array_replace([
            'provider_key' => 'example.relative',
            'shape' => 'relative',
            'start_date' => null,
            'end_date' => null,
            'local_start' => null,
            'local_end' => null,
            'timezone' => null,
            'start_utc' => null,
            'end_utc' => null,
            'offset_days' => $days,
            'duration_seconds' => 'zoned' === $shape ? $duration : null,
            'parameters' => json_encode(['schema' => 'urn:example:payload:relative:1', 'data' => $data],
                \JSON_THROW_ON_ERROR),
        ], $columns), ['content_id' => $s->internal($event)]);

        return Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$s->internal($event)],
            ),
        );
    }

    public function place(Identity $parent, Identity $child, ?int $days = null, ?int $seconds = null): Identity
    {
        $s = $this->source->base;
        $id = Identity::create();
        $s->connection->insert('collection_item', [
            'public_uuid' => $id->bytes(),
            'collection_id' => $s->internal($parent),
            'child_id' => $s->internal($child),
            'position' => 1,
            'offset_days' => $days,
            'offset_seconds' => $seconds,
        ], ['public_uuid' => ParameterType::BINARY]);

        return $id;
    }

    /** @param array<string, mixed> $changes */
    public function rule(array $changes): void
    {
        $s = $this->source;
        $s->base->connection->update('time_rule', $changes, ['content_id' => $s->base->internal($s->event)]);
    }
}
