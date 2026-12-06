<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Exception\AccessDenied;
use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Publishing\EditorialWorkspace;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

final class EditorialPrivacyReadTest extends TestCase
{
    private PublicationScenario $scenario;

    public function testDisplayOperationsFinishWhileTheirTargetsAndGrantsRemainWriteLocked(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $recording = new QueryRecording();
        $reader = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $workspace = InjectedServices::make(EditorialWorkspace::class, [$reader, $s->types]);
            $accounts = InjectedServices::make(Accounts::class, [$reader, $s->accounts->clock]);
            $s->connection->beginTransaction();
            $s->connection->fetchAllAssociative('SELECT id FROM account FOR UPDATE');
            $s->connection->fetchAllAssociative('SELECT id FROM role_assignment FOR UPDATE');
            $s->connection->fetchAllAssociative('SELECT id FROM publication FOR UPDATE');
            self::assertSame('1', $accounts->currentVersion($s->owner, $s->publisher)->version);
            $entries = (new CoreServices($reader, $s->accounts->clock))->resources()->entries;
            self::assertSame('1', $entries->currentVersion($s->owner, $event->id)->version);
            self::assertCount(1, $workspace->publishers($s->owner)->items);
            self::assertSame((string) $s->publisher, (string) $workspace->publisher($s->owner, $s->publisher)->id);
            self::assertSame(
                (string) $s->publisher,
                (string) $workspace->creation($s->owner, $s->publisher, 'calendify.event')->id,
            );
            self::assertCount(1, $workspace->publications($s->owner, $s->publisher)->items);
            self::assertSame((string) $event->id, (string) $workspace->item($s->owner, $event->id)->id);
            self::assertSame((string) $event->id, (string) $workspace->categoryItem($s->owner, $event->id)->id);
            $services = new CoreServices($reader, $s->accounts->clock);
            self::assertSame([], $services->locations()->forPublication($s->owner, $event->id)->items);
            self::assertSame([], $services->people()->forPublication($s->owner, $event->id)->items);
            self::assertSame([], $services->categories()->forPublication($s->owner, $event->id)->items);
            self::assertTrue($s->connection->isTransactionActive());
            self::assertFalse($reader->isTransactionActive());
            self::assertDoesNotMatchRegularExpression(
                '/FOR UPDATE|LOCK IN SHARE MODE|START TRANSACTION|BEGIN\b/i',
                implode("\n", $recording->statements),
            );
        } finally {
            if ($s->connection->isTransactionActive()) {
                $s->connection->rollBack();
            }
            $reader->close();
        }
    }

    public function testTypeFilteringAndContinuationDoNotCountBlindRows(): void
    {
        $s = $this->scenario;
        $hidden = $s->event('hidden-first', 'private');
        $first = $s->event('visible-first');
        $s->calendar('hidden-calendar', 'private');
        $s->event('hidden-middle', 'private');
        $last = $s->event('visible-last');
        $actor = $s->editor('BlindFilter', ['event.manage', 'calendar.manage']);
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$s->connection, $s->types]);
        self::assertCount(5, $workspace->publications($actor, $s->publisher)->items);
        $page = $workspace->publications($actor, $s->publisher, limit: 1, type: 'calendify.event');
        self::assertSame([(string) $first->id],
            array_map(static fn($item): string => (string) $item->id, $page->items),
        );
        self::assertSame((string) $first->id, $page->nextAfter);
        $page = $workspace->publications(
            $actor,
            $s->publisher,
            after: Identity::fromString($page->nextAfter),
            limit: 1,
            type: 'calendify.event',
        );
        self::assertSame([(string) $last->id], array_map(static fn($item): string => (string) $item->id, $page->items));
        self::assertNull($page->nextAfter);
        self::assertSame([],
            $workspace->publications($actor, $s->publisher, limit: 1, type: 'calendify.calendar')->items);
        self::assertNull(
            $workspace->publications($actor, $s->publisher, limit: 1, type: 'calendify.calendar')->nextAfter,
        );
        self::assertNull($workspace->item($actor, $hidden->id)->type);
    }

    public function testBlindChoicesDoNotRevealTypeOrParentPolicyAndWritesRemainAuthorized(): void
    {
        $s = $this->scenario;
        $event = $s->event('hidden-event', 'private');
        $calendar = $s->calendar('hidden-calendar', 'private');
        $s->connection->insert(
            'collection_item',
            [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $s->internal($calendar->id),
                'child_id' => $s->internal($event->id),
                'position' => 0,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $actor = $s->editor(
            'BlindChoices',
            [
                'event.manage',
                'calendar.manage',
                'event.publish',
                'collection.publish',
                'event.link.edit',
                'event.location.edit',
                'event.people.edit',
                'event.categories.edit',
                'person.use',
                'category.use',
            ],
        );
        $types = new TypeRegistry([new EventType(), new CalendarType()],
            recurrenceByType: ['calendify.event' => ['DAILY'], 'calendify.calendar' => ['WEEKLY']]);
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$s->connection, $types]);
        self::assertSame([], $workspace->item($s->owner, $event->id)->recurrenceFrequencies);
        foreach ([$event->id, $calendar->id] as $id) {
            $item = $workspace->item($actor, $id);
            self::assertNull($item->type);
            self::assertSame([], $item->recurrenceFrequencies);
            self::assertSame([], $item->creatableChildren);
            foreach (
                [
                    'canPublish',
                    'canEditWebsite',
                    'canEditLocation',
                    'canEditPeople',
                    'canEditCategories',
                    'canEditRooms',
                    'resolveRelativeFromContext',
                ] as $field
            ) {
                self::assertFalse($item->$field, $field);
            }
        }
        $s->connection->delete('collection_item', ['child_id' => $s->internal($event->id)]);
        self::assertSame(['DAILY'], $workspace->item($s->owner, $event->id)->recurrenceFrequencies);
        self::assertSame([], $workspace->item($actor, $event->id)->recurrenceFrequencies);
        $entries = (new CoreServices($s->connection, $s->accounts->clock))->resources()->entries;
        self::assertSame(
            '2',
            $entries->update($actor, $event->id, '1', EntryPatch::in('en')->withState('draft'))->version,
        );
        self::assertNull($entries->get($actor, $event->id));
    }

    public function testUnreadableDeniedPreflightsMatchMissingWhileReadableDenialsStayForbidden(): void
    {
        $s = $this->scenario;
        $private = $s->event('private-target', 'private');
        $public = $s->event('public-target');
        $visitor = $s->accounts->active('PreflightReader', 'preflight-reader@example.invalid');
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$s->connection, $s->types]);
        $accounts = InjectedServices::make(Accounts::class, [$s->connection]);
        $deletion = InjectedServices::make(PublicationDeletion::class, [$s->connection, $s->types]);
        $entries = (new CoreServices($s->connection, $s->accounts->clock))->resources()->entries;
        foreach (
            [
                [fn(Identity $id) => $entries->currentVersion($visitor, $id), []],
                [
                    fn(Identity $id) => $entries->update(
                        $visitor,
                        $id,
                        '1',
                        EntryPatch::in('en')->withTitle('Guessed'),
                    ),
                    ['title'],
                ],
                [fn(Identity $id) => $workspace->item($visitor, $id), []],
                [fn(Identity $id) => $workspace->categoryItem($visitor, $id), []],
                [fn(Identity $id) => $deletion->plan($visitor, $id), []],
            ] as [$operation, $fields]
        ) {
            self::assertSame($this->failure(fn() => $operation(Identity::create())),
                $this->failure(fn() => $operation($private->id)));
            self::assertSame([FailureKind::AccessDenied, 'access.denied', 'access.denied', $fields],
                $this->failure(fn() => $operation($public->id)));
        }
        self::assertSame($this->failure(fn() => $accounts->currentVersion($visitor, Identity::create())),
            $this->failure(fn() => $accounts->currentVersion($visitor, $s->publisher)));
        self::assertSame('1', $accounts->currentVersion($s->owner, $s->publisher)->version);
        $patch = AccountPatch::empty()->withDisplayName('Guessed');
        self::assertSame($this->failure(fn() => $accounts->update($visitor, Identity::create(), '1', $patch)),
            $this->failure(fn() => $accounts->update($visitor, $s->publisher, '1', $patch)));
    }

    /** @return array{FailureKind,string,string,list<string>} */
    private function failure(Closure $operation): array
    {
        try {
            $operation();
            self::fail('Expected a controlled preflight denial.');
        } catch (Failure $failure) {
            return [
                $failure->kind(),
                $failure->publicCode(),
                $failure->detailCode(),
                $failure instanceof AccessDenied ? $failure->fields : [],
            ];
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped('Set CALENDIFY_TEST_SQL=1 using the disposable SQL service in docs/contributing.md.');
        }
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
