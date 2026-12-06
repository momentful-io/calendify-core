<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\EnumQueryAttribute;
use Calendify\Core\Extension\Contract\Type\QueryableTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class QueryableTypeTest extends TestCase
{
    public function testInstalledQueryableTypeFiltersDeclaredValuesWithoutWideningVisibility(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $scenario = new PublicationScenario();
        try {
            $factory = new CoreServices(
                $scenario->connection, $scenario->accounts->clock,
                types: [new EventType(), new CalendarType(), new QueryableLessonType()],
            );
            $api = $factory->resources();
            $wanted = null;
            foreach (
                [
                    ['public', 'advanced'],
                    ['private', 'advanced'],
                    ['public', 'basic'],
                ] as $index => [$visibility, $level]
            ) {
                $created = $api->entries->create(
                    $scenario->owner,
                    new PublicationDraft(
                        $scenario->publisher, 'example.lesson', 'en', 'Synthetic lesson', 'lesson-' . $index,
                        json_encode(['schema' => 'urn:synthetic:lesson:1', 'data' => ['level' => $level]],
                            JSON_THROW_ON_ERROR), $visibility, 'published',
                    ),
                );
                if (0 === $index) {
                    $wanted = $created->id;
                }
            }
            $query = new CatalogueQuery(
                kind: 'content',
                type: 'example.lesson',
                attributes: ['example.lesson.level' => 'advanced'],
            );
            $reader = $factory->catalogueReader(str_repeat('synthetic-queryable-key-', 3));
            $anonymous = $reader->read(null, $query);
            self::assertCount(1, $anonymous->items);
            self::assertEquals($wanted, $anonymous->items[0]->id);
            self::assertCount(2, $reader->read($scenario->owner, $query)->items);
            $this->expectException(InvalidArgumentException::class);
            $reader->read(
                null,
                new CatalogueQuery(
                    kind: 'content',
                    type: 'example.lesson',
                    attributes: ['example.lesson.level' => 'injected-value'],
                ),
            );
        } finally {
            $scenario->connection->close();
        }
    }
}

/** Independent third-party key; Core owns SQL and current authorization. */
final class QueryableLessonType implements ContentTypeProvider, QueryableTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.lesson',
            PublicationKind::Entry,
            'urn:synthetic:lesson:1',
            'event.create',
            'event.manage',
            'event.publish',
        );
    }

    public function schemas(): iterable
    {
        yield '{"$schema":"https://json-schema.org/draft/2020-12/schema","$id":"urn:synthetic:lesson:1","type":"object","required":["schema","data"],"properties":{"schema":{"const":"urn:synthetic:lesson:1"},"data":{"type":"object","required":["level"],"properties":{"level":{"enum":["basic","advanced"]}},"additionalProperties":false}},"additionalProperties":false}';
    }

    public function queryAttributes(): iterable
    {
        yield new EnumQueryAttribute('example.lesson.level', 'level', ['basic', 'advanced']);
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return [];
    }
}
