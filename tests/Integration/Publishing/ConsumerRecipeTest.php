<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use PHPUnit\Framework\TestCase;

final class ConsumerRecipeTest extends TestCase
{
    public function testFacadeCreationRecipeUsesTheOwningPayloadContractAndCurrentAuthority(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped('Requires the isolated disposable SQL service.');
        }
        $scenario = new PublicationScenario();
        try {
            $api = (new CoreServices($scenario->connection, $scenario->accounts->clock))->resources();
            $create = static fn(AuthenticatedAccount $actor, string $slug) => $api->entries->create(
                $actor,
                PublicationDraft::forType(
                    type: (new EventType())->describe(),
                    publisher: $scenario->publisher,
                    locale: 'en',
                    title: 'Community gathering',
                    slug: $slug,
                    visibility: 'public',
                    state: 'published',
                    time: FixedTimeDefinition::date('2032-01-10'),
                ),
            );
            $revision = $create($scenario->owner, 'recipe-event');
            $entry = $api->entries->get(null, $revision->id);
            self::assertNotNull($entry);
            self::assertSame('Community gathering', $entry->title);
            self::assertSame('calendify.event', $entry->type);
            $payload = $scenario->connection->fetchOne(
                'SELECT attributes FROM content WHERE id=?',
                [$scenario->internal($revision->id)],
            );
            self::assertSame(
                (new EventType())->describe()->payloadSchema,
                json_decode($payload, flags: \JSON_THROW_ON_ERROR)->schema,
            );
            $unprivileged = $scenario->accounts->active('RecipeVisitor', 'recipe-visitor@example.invalid');
            try {
                $create($unprivileged, 'denied-recipe');
                self::fail('A descriptor must not grant creation authority.');
            } catch (Failure $failure) {
                self::assertSame('access.denied', $failure->publicCode());
            }
            $invalid = PublicationDraft::forType(
                type: (new EventType())->describe(),
                publisher: $scenario->publisher,
                locale: 'en',
                title: 'Invalid payload',
                slug: 'invalid-recipe',
                data: ['unknownField' => 'rejected'],
                time: FixedTimeDefinition::date('2032-01-10'),
            );
            try {
                $api->entries->create($scenario->owner, $invalid);
                self::fail('Convenience must retain installed schema validation.');
            } catch (Failure $failure) {
                self::assertSame('request.invalid', $failure->publicCode());
            }
        } finally {
            $scenario->connection->close();
        }
    }
}
