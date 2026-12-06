<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MainCollectionChoicesTest extends TestCase
{
    private PublicationScenario $base;
    private RecordingOperationLogger $logs;

    /** @return iterable<string,array{InheritanceScope}> */
    public static function inheritanceScopes(): iterable
    {
        yield 'same publisher' => [InheritanceScope::SamePublisher];
        yield 'authorised both' => [InheritanceScope::AuthorizedBoth];
    }

    public function testOrdinaryEventNeedsNeitherMainNorMembershipAndReadHasNoEffects(): void
    {
        $s = $this->base;
        $event = $s->event();
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $result = $api->editorial->mainCollectionChoices($s->owner, $event->id);
        self::assertTrue($result->previewAvailable);
        self::assertNull($result->current);
        self::assertSame([], $result->choices);
        self::assertNull($result->next);
        self::assertSame('1', $result->version);
        self::assertSame(
            '1',
            $api->entries->update($s->owner, $event->id, '1', EntryPatch::in('en')->withoutMainCollection())->version,
        );
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        self::assertSame([], $this->logs->matching('publication.update'));
    }

    public function testCurrentReadableMembershipChoicesPageWithoutDuplicatingAndUseTitleOnlyLocaleFallback(): void
    {
        $s = $this->base;
        $event = $s->event();
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $expected = [];
        foreach (range(1, 3) as $n) {
            $calendar = $s->calendar('calendar-' . $n);
            $api->collections->update(
                $s->owner,
                $calendar->id,
                '1',
                CollectionPatch::in('de')->withTitle('Erfundener Kalender ' . $n),
            );
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                '2',
            );
            $expected[] = (string) $calendar->id;
        }
        sort($expected, SORT_STRING);
        $api->entries->update(
            $s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withMainCollection(Identity::fromString($expected[1])),
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording, operationLogger: $this->logs);
        try {
            $editorial = (new CoreFactory($connection, $s->accounts->clock))->resources()->editorial;
            $seen = [];
            $after = null;
            do {
                $page = $editorial->mainCollectionChoices($s->owner, $event->id, 'de-AT', $after, 1);
                self::assertTrue($page->previewAvailable);
                self::assertSame($expected[1], (string) $page->current?->id);
                self::assertSame('de', $page->current?->titleLocale);
                self::assertCount(1, $page->choices);
                self::assertSame('de', $page->choices[0]->titleLocale);
                self::assertStringStartsWith('Erfundener Kalender ', $page->choices[0]->title ?? '');
                $seen[] = (string) $page->choices[0]->id;
                $after = null === $page->next ? null : Identity::fromString($page->next);
            } while (null !== $after);
            self::assertSame($expected, $seen);
            foreach ($recording->statements as $sql) {
                self::assertDoesNotMatchRegularExpression(
                    '/\bSELECT\b[^;]*\b(?:body|summary|attributes|preference|target_key)\b/i',
                    $sql,
                );
            }
        } finally {
            $connection->close();
        }
    }

    public function testBlindManagerHasNoMembershipOrTitleHydrationAndCanExplicitlyClear(): void
    {
        $s = $this->base;
        $event = $s->event(visibility: 'private');
        $calendar = $s->calendar(visibility: 'private');
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $api->collections->attach($s->owner, Identity::create(), new MembershipDraft($calendar->id, $event->id), '1');
        $api->entries->update($s->owner, $event->id, '1', EntryPatch::in('en')->withMainCollection($calendar->id));
        $actor = $s->editor('BlindMainEditor', ['event.manage']);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording, operationLogger: $this->logs);
        try {
            $editorial = (new CoreFactory($connection, $s->accounts->clock))->resources()->editorial;
            $page = $editorial->mainCollectionChoices($actor, $event->id);
            self::assertFalse($page->previewAvailable);
            self::assertNull($page->current);
            self::assertSame([], $page->choices);
            self::assertNull($page->next);
            self::assertStringNotContainsString((string) $calendar->id, serialize($page));
            foreach ($recording->statements as $sql) {
                self::assertStringNotContainsString('FROM publication_text', $sql);
                self::assertStringNotContainsString('FROM collection_item', $sql);
            }
            $result = (new CoreFactory($connection, $s->accounts->clock))->resources()->entries->update(
                $actor,
                $event->id,
                $page->version,
                EntryPatch::in('en')->withoutMainCollection(),
            );
            self::assertSame((string) ((int) $page->version + 1), $result->version);
            self::assertNull(
                $s->connection->fetchOne(
                    'SELECT main_collection_id FROM publication WHERE id=?',
                    [$s->internal($event->id)],
                ),
            );
            self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_item'));
        } finally {
            $connection->close();
        }
    }

    public function testPublicChildDoesNotExposePrivateParentInCurrentOrContinuation(): void
    {
        $s = $this->base;
        $event = $s->event();
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $write = $api->entries->update($s->owner, $event->id, '1', EntryPatch::in('en')->withInheritanceMode('locked'));
        $hidden = $s->calendar('hidden', 'private');
        $visible = $s->calendar('visible');
        foreach ([$hidden, $visible] as $parent) {
            $api->collections->attach($s->owner, Identity::create(), new MembershipDraft($parent->id, $event->id), '1');
        }
        $api->entries->update(
            $s->owner,
            $event->id,
            $write->version,
            EntryPatch::in('en')->withMainCollection($hidden->id),
        );
        $actor = $s->editor('PublicMainEditor', ['event.manage']);
        $page = $api->editorial->mainCollectionChoices($actor, $event->id, limit: 1);
        self::assertFalse($page->previewAvailable);
        self::assertNull($page->current);
        self::assertCount(1, $page->choices);
        self::assertSame((string) $visible->id, (string) $page->choices[0]->id);
        self::assertNull($page->next);
        self::assertStringNotContainsString((string) $hidden->id, serialize($page));
    }

    public function testParentManagementDoesNotAuthorizeChildSettingAndDenialIsAudited(): void
    {
        $s = $this->base;
        $event = $s->event();
        $actor = $s->editor('ParentOnlyMain', ['calendar.manage']);
        $this->refused(
            fn() => (new CoreFactory(
                $s->connection, $s->accounts->clock,
            ))->resources()->editorial->mainCollectionChoices($actor, $event->id),
            'access.denied',
        );
        $denials = $this->logs->matching('authorization.denied', 'denied');
        self::assertCount(1, $denials);
        self::assertSame('event.manage', $denials[0]['reasonCode']);
    }

    private function refused(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Current authority/reference/version must refuse.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testNonmemberAndStaleWritesPreserveRelationshipAndVersions(): void
    {
        $s = $this->base;
        $event = $s->event();
        $one = $s->calendar();
        $two = $s->calendar('two');
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        $this->refused(
            fn() => $api->entries->update(
                $s->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withMainCollection($two->id),
            ),
            'membership.main_requires_membership',
        );
        $api->collections->attach($s->owner, Identity::create(), new MembershipDraft($one->id, $event->id), '1');
        $write = $api->entries->update($s->owner, $event->id, '1', EntryPatch::in('en')->withMainCollection($one->id));
        $this->refused(
            fn() => $api->entries->update($s->owner, $event->id, '1', EntryPatch::in('en')->withoutMainCollection()),
            'write.precondition_failed',
        );
        self::assertSame(
            $s->internal($one->id),
            (string) $s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE id=?',
                [$s->internal($event->id)],
            ),
        );
        self::assertSame($write->version, $s->version($event->id));
    }

    public function testInvalidQueryAndRevokedSessionRefuse(): void
    {
        $s = $this->base;
        $event = $s->event();
        $api = (new CoreFactory($s->connection, $s->accounts->clock))->resources();
        foreach ([['bad locale', 30], ['en', 0], ['en', 101]] as [$locale, $limit]) {
            try {
                $api->editorial->mainCollectionChoices($s->owner, $event->id, $locale, limit: $limit);
                self::fail('Closed query bounds must refuse.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('main_collection.invalid_query', $failure->getMessage());
            }
        }
        $s->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE id=?',
            [$s->accounts->internal($s->owner)],
        );
        $this->refused(fn() => $api->editorial->mainCollectionChoices($s->owner, $event->id),
            'authentication.no_longer_valid');
    }

    #[DataProvider('inheritanceScopes')]
    public function testSetterParentReadAgreesWithCurrentConfiguredOrdinaryRead(InheritanceScope $scope): void
    {
        $s = $this->base;
        $event = $s->event();
        $parent = $s->calendar('parent');
        $hidden = $s->calendar('hidden', 'private');
        $api = (new CoreFactory(
            $s->connection, $s->accounts->clock, configuration: new CoreConfiguration(
                inheritanceScope: $scope,
            ),
        ))->resources();
        $api->collections->attach($s->owner, Identity::create(), new MembershipDraft($parent->id, $event->id), '1');
        // Invented restored/incoherent main audience, not a production-state allegation.
        $s->connection->update(
            'publication',
            ['main_collection_id' => $s->internal($hidden->id), 'visibility_inheritance' => 'follow_main'],
            ['id' => $s->internal($parent->id)],
        );
        $actor = $s->editor('ConfiguredMainEditor', ['event.manage']);
        $ordinary = $api->find($actor, $parent->id);
        $page = $api->editorial->mainCollectionChoices($actor, $event->id);
        if (InheritanceScope::SamePublisher === $scope) {
            self::assertNull($ordinary);
            self::assertSame([], $page->choices);
            $this->refused(
                fn() => $api->entries->update(
                    $actor,
                    $event->id,
                    $page->version,
                    EntryPatch::in('en')->withMainCollection($parent->id),
                ),
                'access.denied',
            );
            self::assertSame('1', $s->version($event->id));
        } else {
            self::assertNotNull($ordinary);
            self::assertCount(1, $page->choices);
            self::assertSame(
                '2',
                $api->entries->update(
                    $actor,
                    $event->id,
                    $page->version,
                    EntryPatch::in('en')->withMainCollection($parent->id),
                )->version,
            );
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->base = new PublicationScenario($this->logs);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
