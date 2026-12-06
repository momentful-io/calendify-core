<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Module\Publishing\Http\Resource\DeletionPreviewResource;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Tests\Fixtures\Publishing\MainCollectionWrites;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeletionPlanningTest extends TestCase
{
    private PublicationScenario $base;
    private Memberships $members;
    private RecordingOperationLogger $logs;

    /** @return iterable<string,array{InheritanceScope}> */
    public static function mainReadScopes(): iterable
    {
        yield 'same publisher' => [InheritanceScope::SamePublisher];
        yield 'authorised both' => [InheritanceScope::AuthorizedBoth];
    }

    public function testPublicFacadeDiscoversExactCurrentMembershipParentsWithoutEffects(): void
    {
        $event = $this->base->event();
        $one = $this->base->calendar('one');
        $two = $this->base->calendar('two');
        foreach ([$one, $two] as $parent) {
            $this->members->attach(
                $this->base->owner,
                Identity::create(),
                new MembershipDraft($parent->id, $event->id),
                '1',
            );
        }
        $api = (new CoreFactory($this->base->connection, $this->base->accounts->clock))->deletions();
        $preview = $api->plan($this->base->owner, $event->id);
        self::assertEquals($event->id, $preview->target);
        self::assertSame('Invented event', $preview->title);
        self::assertSame('en', $preview->titleLocale);
        self::assertSame('calendify.event', $preview->type);
        self::assertSame($preview->type, DeletionPreviewResource::from($preview)->type);
        self::assertSame([(string) $event->id => '1'], $preview->plan->targets);
        $parents = [(string) $one->id => '2', (string) $two->id => '2'];
        ksort($parents);
        self::assertSame($parents, $preview->plan->parents);
        self::assertSame([], $preview->plan->clearMain);
        self::assertSame(3, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertCount(
            0,
            array_filter(
                $this->logs->events(),
                static fn(array $event): bool => 'publication.delete' === $event['event'],
            ),
        );
        $api->deleteMany($this->base->owner, $preview->plan->targets);
        self::assertSame(2, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame('3', $this->base->version($one->id));
        self::assertSame('3', $this->base->version($two->id));
    }

    public function testDeletingCollectionClearsCurrentMainAndKeepsIndependentContent(): void
    {
        $event = $this->base->event();
        $calendar = $this->base->calendar();
        $this->members->attach(
            $this->base->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            '1',
        );
        InjectedServices::make(
            MainCollectionWrites::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        )->set($this->base->owner, $event->id, '1', $calendar->id);
        $deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $preview = $deletion->plan($this->base->owner, $calendar->id);
        self::assertSame([(string) $calendar->id => '2'], $preview->plan->targets);
        self::assertSame([], $preview->plan->parents);
        self::assertSame([(string) $event->id => '2'], $preview->plan->clearMain);
        $deletion->deleteMany($this->base->owner, $preview->plan->targets);
        self::assertSame('3', $this->base->version($event->id));
        self::assertNull($this->base->connection->fetchOne('SELECT main_collection_id FROM publication'));
        self::assertSame(1, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM content'));
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM collection_subscription'));
    }

    public function testBlindDeletionPlanHasNoTitleAndReadsNoTextTimeOrPersonalPayload(): void
    {
        $event = $this->base->event(visibility: 'private');
        $actor = $this->base->editor('BlindDeleter', ['publication.delete']);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $preview = (new CoreFactory($connection, $this->base->accounts->clock))
                ->deletions()->plan($actor, $event->id);
            self::assertNull($preview->title);
            self::assertNull($preview->titleLocale);
            self::assertNull($preview->type);
            self::assertNull(DeletionPreviewResource::from($preview)->type);
            self::assertSame([(string) $event->id => '1'], $preview->plan->targets);
            foreach ($recording->statements as $sql) {
                self::assertDoesNotMatchRegularExpression(
                    '/\bSELECT\b[\s\S]*\b(?:publication_text|time_rule|personal_selection|media_asset)\b/i',
                    $sql,
                );
            }
            self::assertSame('1', $this->base->version($event->id));
        } finally {
            $connection->close();
        }
    }

    public function testDeletePermissionDoesNotGrantParentEditingOrPrivateMetadata(): void
    {
        $event = $this->base->event();
        $calendar = $this->base->calendar(visibility: 'private');
        $this->members->attach(
            $this->base->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            '1',
        );
        $actor = $this->base->editor('OnlyDelete', ['publication.delete']);
        $this->denied(
            fn() => InjectedServices::make(
                PublicationDeletion::class,
                [$this->base->connection, $this->base->accounts->clock, $this->base->types],
            )->plan($actor, $event->id),
            'resource.not_found',
        );
        self::assertSame('1', $this->base->version($event->id));
        self::assertSame('2', $this->base->version($calendar->id));
        $denials = array_values(
            array_filter(
                $this->logs->events(),
                static fn(array $event): bool => 'authorization.denied' === $event['event'],
            ),
        );
        self::assertCount(1, $denials);
        self::assertSame('calendar.manage', $denials[0]['reasonCode']);
        $api = (new CoreFactory($this->base->connection, $this->base->accounts->clock))->resources();
        $api->collections->update(
            $this->base->owner,
            $calendar->id,
            '2',
            CollectionPatch::in('en')->withVisibility('public'),
        );
        $this->denied(
            fn() => InjectedServices::make(
                PublicationDeletion::class,
                [$this->base->connection, $this->base->accounts->clock, $this->base->types],
            )->plan($actor, $event->id),
            'access.denied',
        );
        self::assertSame('1', $this->base->version($event->id));
        self::assertSame('3', $this->base->version($calendar->id));
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    #[DataProvider('mainReadScopes')]
    public function testOptionalDeletionTitleMatchesConfiguredOrdinaryReadAdmission(InheritanceScope $scope): void
    {
        $s = $this->base;
        $event = $s->event();
        $calendar = $s->calendar(visibility: 'private');
        $this->members->attach($s->owner, Identity::create(), new MembershipDraft($calendar->id, $event->id), '1');
        InjectedServices::make(MainCollectionWrites::class, [$s->connection, $s->accounts->clock, $s->types])->set(
            $s->owner,
            $event->id,
            '1',
            $calendar->id,
        );
        $s->connection->update(
            'publication',
            ['visibility' => 'public', 'visibility_inheritance' => 'follow_main'],
            ['id' => $s->internal($event->id)],
        );
        $actor = $s->editor('DeleteWithoutRead', ['publication.delete', 'calendar.manage']);
        $factory = new CoreFactory(
            $s->connection, $s->accounts->clock, configuration: new CoreConfiguration(
                inheritanceScope: $scope,
            ),
        );
        $ordinary = $factory->resources()->entries->get($actor, $event->id);
        $preview = $factory->deletions()->plan($actor, $event->id);
        self::assertSame($ordinary?->title, $preview->title);
        self::assertSame($ordinary?->type, $preview->type);
        self::assertSame(InheritanceScope::AuthorizedBoth === $scope, null !== $preview->title);
    }

    public function testManageAndAdministratorAreNotDeletionAuthority(): void
    {
        $event = $this->base->event();
        $manager = $this->base->editor('OnlyManage', ['event.manage']);
        $deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        foreach ([$manager, $this->base->admin] as $actor) {
            $this->denied(fn() => $deletion->plan($actor, $event->id), 'access.denied');
        }
        self::assertSame('1', $this->base->version($event->id));
    }

    public function testPreviewIsNotAuthorityToDeleteANewerVersion(): void
    {
        $event = $this->base->event();
        $deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $preview = $deletion->plan($this->base->owner, $event->id);
        InjectedServices::make(
            PublicationEdits::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        )->update($this->base->owner, $event->id, '1', EntryPatch::in('en')->withTitle('Changed title'));
        $this->denied(fn() => $deletion->deleteMany($this->base->owner, $preview->plan->targets),
            'write.precondition_failed');
        self::assertSame('Changed title', $deletion->plan($this->base->owner, $event->id)->title);
        self::assertSame('2', $this->base->version($event->id));
    }

    public function testUnsupportedReferencesAndOutsideCanonicalGraphRefuseBeforeOptionalTitle(): void
    {
        $event = $this->base->event();
        $deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $this->base->connection->executeStatement(
            'CREATE TABLE invented_plan_dependency (publication_id BIGINT UNSIGNED NOT NULL,FOREIGN KEY(publication_id) REFERENCES publication(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        try {
            $this->denied(fn() => $deletion->plan($this->base->owner, $event->id),
                'deletion.references_require_resolution');
        } finally {
            $this->base->connection->executeStatement('DROP TABLE invented_plan_dependency');
        }
        $schedule = $this->base->calendar();
        $this->base->connection->update(
            'collection',
            ['context_content_id' => $this->base->internal($event->id)],
            ['id' => $this->base->internal($schedule->id)],
        );
        $this->denied(fn() => $deletion->plan($this->base->owner, $event->id),
            'deletion.references_require_resolution',
        );
        self::assertSame(2, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testDisabledTypeAndFuturePayloadNeedNoProviderExecutionForExplicitDeletion(): void
    {
        $event = $this->base->event();
        $this->base->connection->executeStatement(
            'UPDATE content SET attributes=?',
            ['{"schema":"urn:calendify:payload:content-event:99","data":{"future":true}}'],
        );
        $deletion = (new CoreFactory($this->base->connection, $this->base->accounts->clock, types: [new CalendarType()],
        ))->deletions();
        $preview = $deletion->plan($this->base->owner, $event->id);
        self::assertSame('Invented event', $preview->title);
        self::assertSame('calendify.event', $preview->type);
        $deletion->deleteMany($this->base->owner, $preview->plan->targets);
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testUnavailableCollectionCanBeExplicitlyDeletedWithoutInterpretingItsPayload(): void
    {
        $calendar = $this->base->calendar();
        $this->base->connection->executeStatement(
            'UPDATE collection SET settings=?',
            ['{"schema":"urn:calendify:payload:collection-calendar:99","data":{"future":true}}'],
        );
        $deletion = (new CoreFactory($this->base->connection, $this->base->accounts->clock, types: []))->deletions();
        $preview = $deletion->plan($this->base->owner, $calendar->id);
        self::assertSame('calendify.calendar', $preview->type);
        $deletion->deleteMany($this->base->owner, $preview->plan->targets);
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testUnavailableCollectionStillRespectsDisabledGlobalManagement(): void
    {
        $calendar = $this->base->calendar();
        $api = (new CoreFactory($this->base->connection, $this->base->accounts->clock, types: [],
            configuration: new CoreConfiguration(capabilities: new CoreCapabilities(globalCollectionManagement: false)),
        ))->deletions();
        $this->denied(fn() => $api->plan($this->base->owner, $calendar->id), 'capability.unavailable');
        $this->denied(
            fn() => $api->deleteMany($this->base->owner, (new DeletionPlan([(string) $calendar->id => '1']))->targets),
            'capability.unavailable',
        );
        self::assertSame('1', $this->base->version($calendar->id));
        self::assertCount(
            0,
            array_filter(
                $this->logs->events(),
                static fn(array $event): bool => 'publication.delete' === $event['event'],
            ),
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->base = new PublicationScenario($this->logs);
        $this->members = InjectedServices::make(
            Memberships::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
