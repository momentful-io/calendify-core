<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Importing\ImportItems;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use DomainException;
use PHPUnit\Framework\TestCase;

final class OperatingCapabilitiesTest extends TestCase
{
    private PublicationScenario $scenario;
    private Connection $restricted;

    public function testStandaloneNativeImportCompositionCannotIgnoreItsConfiguredLimits(): void
    {
        $s = $this->scenario;
        $imports = (new ImportServices())->create(
            $this->restricted,
            $s->accounts->clock,
            [new EventType(), new CalendarType()],
            configuration: new CoreConfiguration(capabilities: new CoreCapabilities(globalCollectionCreation: false)),
        );
        $source = $imports->sources->register($s->owner, $s->publisher, 'invented-native-limits', 'synthetic.nodes:1');
        $this->refused(
            fn() => $imports->items->apply(
                $s->owner,
                $source->id,
                '1',
                new ImportPublication('calendar', 'new', $this->calendarDraft()),
            ),
            'access.denied',
        );
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        $this->refused(
            fn() => (new CoreFactory($this->restricted, $s->accounts->clock))->resources()->collections->create(
                $s->owner,
                $this->calendarDraft(),
            ),
            'access.denied',
        );
    }

    private function refused(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('A disabled function succeeded.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    private function calendarDraft(): PublicationDraft
    {
        return new PublicationDraft(
            $this->scenario->publisher,
            'calendify.calendar',
            'en',
            'Disabled calendar',
            'disabled-calendar',
            '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
            'public',
            'published',
        );
    }

    public function testSingleCollectionDisablesBrowseAndCreationEvenForAdminWithoutIsolatingOrdinaryReads(): void
    {
        $s = $this->scenario;
        $one = $s->calendar();
        $two = $s->calendar('calendar-two');
        $private = $s->calendar('private-calendar', 'private');
        $factory = $this->factory(new CoreCapabilities(directory: false, globalCollectionCreation: false));
        $api = $factory->resources();
        foreach ([$one, $two] as $item) {
            self::assertSame((string) $item->id, (string) $api->find(null, $item->id)?->id);
        }
        self::assertNull($api->find(null, $private->id));
        self::assertNotNull($api->find($s->owner, $private->id));
        $this->refused(fn() => $api->collections->create($s->admin, $this->calendarDraft()), 'access.denied');
        $this->refused(fn() => $factory
            ->catalogueReader(str_repeat('c', 32))->read($s->admin, new CatalogueQuery()), 'capability.unavailable');
        $this->refused(fn() => $factory->discoveryReader(str_repeat('d', 32))->sections(), 'capability.unavailable');
        $api->collections->update($s->owner, $one->id, '1', CollectionPatch::in('en')->withTitle('Still editable'));
        self::assertSame('Still editable', $api->find(null, $one->id)?->title);
        $this->refused(
            fn() => (new CoreFactory($this->restricted, $s->accounts->clock))->resources()->collections->create(
                $s->owner,
                $this->calendarDraft(),
            ),
            'access.denied',
        );
        self::assertCount(
            3,
            $factory
                ->catalogueReader(str_repeat('c', 32))->read($s->owner, new CatalogueQuery(personal: 'owned'))->items,
        );
    }

    private function factory(CoreCapabilities $capabilities): CoreFactory
    {
        return new CoreFactory(
            $this->restricted,
            $this->scenario->accounts->clock,
            configuration: new CoreConfiguration(capabilities: $capabilities),
        );
    }

    public function testSingleEventKeepsScheduleSessionWritesAndPrivateSafeReadsButBlocksGlobalMutations(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $calendar = $s->calendar();
        $factory = $this->factory(
            new CoreCapabilities(
                directory: false,
                globalCollectionCreation: false,
                globalCollectionManagement: false,
                independentContentCreation: false,
                programmeStarts: false,
                globalSubscriptions: false,
            ),
        );
        $api = $factory->resources();
        $schedule = $api->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.schedule',
                'en',
                'Local schedule',
                'local-schedule',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: '1',
            ),
        );
        $session = $api->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.session',
                'en',
                'Local session',
                'local-session',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'Europe/Berlin'),
                context: $schedule->id,
                contextVersion: '1',
            ),
        );
        self::assertSame('calendify.session', $api->find(null, $session->id)?->type);
        self::assertNotNull($api->find(null, $calendar->id));
        $api->entries->update(
            $s->owner,
            $event->id,
            $s->version($event->id),
            EntryPatch::in('en')->withTitle('Updated event website'),
        );
        $this->refused(
            fn() => $api->collections->update(
                $s->admin,
                $calendar->id,
                '1',
                CollectionPatch::in('en')->withTitle('Forbidden'),
            ),
            'access.denied',
        );
        $this->refused(
            fn() => $api->deletions->deleteMany(
                $s->owner,
                (new DeletionPlan([(string) $calendar->id => '1']))->targets,
            ),
            'capability.unavailable',
        );
        $this->refused(fn() => $factory
            ->personalMarks()->set($s->owner, $calendar->id, 'follow', true), 'capability.unavailable');
        $this->refused(fn() => $factory
            ->programmeRuns()->start($s->owner, Identity::create(), $calendar->id, '2026-11-04', 'UTC'),
            'capability.unavailable');
        self::assertCount(
            1,
            $factory
                ->catalogueReader(str_repeat('c', 32))->read(
                    null,
                    new CatalogueQuery(schedules: [$schedule->id]),
                )->items,
        );
        $lists = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('c', 32)));
        self::assertSame([(string) $schedule->id],
            array_map(static fn($item): string => (string) $item->id,
                $lists->collections->list(null, new CatalogueQuery(context: $event->id))->items));
        $this->refused(fn() => $lists->collections->list(null, new CatalogueQuery()), 'capability.unavailable');
    }

    public function testImportCannotCreateDisabledCollectionsAndOldSubscriptionsCanStillBeRemoved(): void
    {
        $s = $this->scenario;
        $calendar = $s->calendar();
        (new CoreFactory($s->connection, $s->accounts->clock))
            ->personalMarks()->set($s->owner, $calendar->id, 'follow', true);
        $factory = $this->factory(new CoreCapabilities(globalCollectionCreation: false, globalSubscriptions: false));
        $marks = $factory->personalMarks();
        self::assertTrue($marks->has($s->owner, $calendar->id, 'follow'));
        $marks->set($s->owner, $calendar->id, 'follow', false);
        self::assertFalse($marks->has($s->owner, $calendar->id, 'follow'));
        $source = InjectedServices::make(ImportSources::class, [$this->restricted, $s->accounts->clock])->register(
            $s->owner,
            $s->publisher,
            'invented-limits',
            'synthetic.nodes:1',
        );
        $items = InjectedServices::make(ImportItems::class, [$this->restricted, $s->accounts->clock, $s->types]);
        $this->refused(
            fn() => $items->apply(
                $s->owner,
                $source->id,
                '1',
                new ImportPublication('calendar', 'new', $this->calendarDraft()),
            ),
            'access.denied',
        );
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->restricted = SyntheticDatabase::connect();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
            $this->restricted->close();
        }
    }
}
