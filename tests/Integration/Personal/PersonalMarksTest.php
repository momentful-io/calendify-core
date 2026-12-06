<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

/** Actual authoring, exact mark writes and personal reads; no direct personal_selection fixture inserts. */
final class PersonalMarksTest extends TestCase
{
    private PublicationScenario $s;
    private CoreFactory $factory;
    private AuthenticatedAccount $alice;

    public function testExactFavoriteFollowsAMovedSeriesWithoutSelectingAnotherPerformance(): void
    {
        $first = $this->s->event();
        $second = $this->s->event('another-performance');
        $target = $this->target($first->id);
        $other = $this->target($second->id);
        $marks = $this->factory->personalMarks();
        $marks->set($this->alice, $target, 'like', true);
        $marks->set($this->alice, $target, 'like', true);
        self::assertTrue($marks->has($this->alice, $target, 'like'));
        self::assertFalse($marks->has($this->alice, $first->id, 'like'));
        self::assertFalse($marks->has($this->alice, $other, 'like'));
        self::assertCount(1, $this->items($this->alice));
        $api = $this->factory->resources();
        $view = $api->find($this->s->owner, $first->id);
        self::assertNotNull($view);
        $api->entries->update(
            $this->s->owner,
            $first->id,
            $view->version,
            EntryPatch::in('en')->withFixedTime(
                FixedTimeDefinition::date('2026-11-02'),
                series: $target->series ?? throw new LogicException('Synthetic series missing.'),
            ),
        );
        $items = $this->items($this->alice);
        self::assertCount(1, $items);
        self::assertTrue($target->sameAs($items[0]->target));
        self::assertSame('2026-11-02', $items[0]->time->startDate);
        $marks->set($this->alice, $target, 'ignore', true);
        self::assertCount(0, $this->items($this->alice));
        $state = $marks->states($this->alice, [$target, $other]);
        self::assertTrue($state[$target->key()]->favorite);
        self::assertTrue($state[$target->key()]->ignored);
        self::assertFalse($state[$other->key()]->favorite);
        $marks->set($this->alice, $target, 'ignore', false);
        self::assertCount(1, $this->items($this->alice));
        $bob = $this->s->accounts->active('MarkBob', 'mark-bob@example.invalid');
        $marks->set($bob, $target, 'like', false);
        self::assertTrue($marks->has($this->alice, $target, 'like'));
        $this->refused(
            fn() => $marks->set(
                $this->alice,
                SelectionTarget::occurrence(
                    $second->id,
                    $target->series ?? throw new LogicException('Synthetic series missing.'),
                    'unit',
                ),
                'like',
                true,
            ),
            'selection.invalid_target',
        );
        $this->refused(
            fn() => $marks->set(
                $this->alice,
                SelectionTarget::occurrence(
                    $first->id,
                    $target->series ?? throw new LogicException('Synthetic series missing.'),
                    'not-a-real-original',
                ),
                'like',
                true,
            ),
            'selection.invalid_original_key',
        );
        $this->refused(fn() => $marks->set($this->alice, $target, 'follow', true),
            'selection.collection_target_required');
        self::assertSame(1, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
    }

    private function target(Identity $publication): SelectionTarget
    {
        $view = $this->factory
            ->resources()->find($this->s->owner, $publication) ?? throw new LogicException(
                'Synthetic publication missing.',
            );

        return SelectionTarget::occurrence($publication, Identity::fromString((string) $view->rules[0]['id']), 'unit');
    }

    /** @return list<OccurrenceItem> */
    private function items(AuthenticatedAccount $actor): array
    {
        return $this->factory
            ->personalStreamReader(str_repeat('synthetic-exact-mark-', 3))->read(
                $actor,
                new OccurrenceQuery('2026-11-01', '2026-12-01', 'Europe/Berlin', pageSize: 100),
            )->items;
    }

    private function refused(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('An invalid exact personal action succeeded.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testPrivateSourceDeniesNewMarksButOwnRemovalNeedsNoSourceRead(): void
    {
        $event = $this->s->event();
        $target = $this->target($event->id);
        $marks = $this->factory->personalMarks();
        $marks->set($this->alice, $target, 'like', true);
        $api = $this->factory->resources();
        $api->entries->update(
            $this->s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertNull($api->find($this->alice, $event->id));
        self::assertFalse($marks->has($this->alice, $target, 'like'));
        self::assertFalse($marks->states($this->alice, [$target])[$target->key()]->favorite);
        $this->refused(fn() => $marks->set($this->alice, $target, 'ignore', true), 'access.denied');
        $marks->set($this->alice, $target, 'like', false);
        $marks->set($this->alice, $target, 'like', false);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
    }

    public function testRepeatedPlacementsAndIndependentStartsRemainExactAndForeignRunsRefuse(): void
    {
        $api = $this->factory->resources();
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.programme',
                'en',
                'Exact placement programme',
                'exact-placement-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}',
                'public',
                'published',
            ),
        );
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Repeated day one',
                'repeated-exact-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(0),
                context: $programme->id,
                contextVersion: '1',
            ),
        );
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($programme->id, $entry->id, offsetDays: 2),
            '2',
        );
        $runs = $this->factory->programmeRuns();
        $first = Identity::create();
        $second = Identity::create();
        $runs->start($this->alice, $first, $programme->id, '2026-11-01', 'Europe/Berlin');
        $runs->start($this->alice, $second, $programme->id, '2026-11-01', 'Europe/Berlin');
        $items = $this->items($this->alice);
        self::assertCount(4, $items);
        $targets = array_map(static fn(OccurrenceItem $item): SelectionTarget => $item->target, $items);
        $marks = $this->factory->personalMarks();
        $marks->set($this->alice, $targets[0], 'like', true);
        $states = $marks->states($this->alice, $targets);
        self::assertCount(1, array_filter($states, static fn($state): bool => $state->favorite));
        $marks->set($this->alice, $targets[0], 'ignore', true);
        self::assertCount(3, $this->items($this->alice));
        $marks->set($this->alice, $targets[0], 'ignore', false);
        self::assertCount(4, $this->items($this->alice));
        $series = $targets[0]->series ?? throw new LogicException('Synthetic series missing.');
        $original = $targets[0]->originalKey ?? throw new LogicException('Synthetic original missing.');
        $path = $targets[0]->path ?? throw new LogicException('Synthetic placement missing.');
        $bob = $this->s->accounts->active('RunBob', 'run-bob@example.invalid');
        $foreign = Identity::create();
        $runs->start($bob, $foreign, $programme->id, '2026-11-01', 'Europe/Berlin');
        $this->refused(
            fn() => $marks->set(
                $this->alice,
                SelectionTarget::personal($entry->id, $series, $original, $foreign, $path),
                'like',
                true,
            ),
            'resource.not_found',
        );
        $this->refused(
            fn() => $marks->set(
                $this->alice,
                SelectionTarget::personal(
                    $entry->id,
                    $series,
                    $original,
                    $first,
                    PlacementPath::fromString((string) Identity::create()),
                ),
                'like',
                true,
            ),
            'resource.not_found',
        );
        $selectedRun = $targets[0]->run ?? throw new LogicException('Synthetic run missing.');
        $runs->end($this->alice, $selectedRun);
        self::assertCount(2, $this->items($this->alice));
        self::assertTrue($marks->has($this->alice, $targets[0], 'like'));
        $this->refused(fn() => $marks->set($this->alice, $targets[0], 'like', true), 'resource.not_found');
        $marks->set($this->alice, $targets[0], 'like', false);
        self::assertFalse($marks->has($this->alice, $targets[0], 'like'));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
    }

    public function testSessionFavoritesUseTheExistingAgendaAndKeepOtherSessionsSeparate(): void
    {
        $api = $this->factory->resources();
        $event = $this->s->event();
        $schedule = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.schedule',
                'en',
                'Exact agenda',
                'exact-agenda',
                '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                'public',
                'published',
                context: $event->id,
                contextVersion: '1',
            ),
        );
        $first = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.session',
                'en',
                'Exact session one',
                'exact-session-one',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                context: $schedule->id,
                contextVersion: '1',
            ),
        );
        $second = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.session',
                'en',
                'Exact session two',
                'exact-session-two',
                '{"schema":"urn:calendify:payload:content-session:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'UTC'),
                context: $schedule->id,
                contextVersion: '2',
            ),
        );
        $target = $this->target($first->id);
        $other = $this->target($second->id);
        $marks = $this->factory->personalMarks();
        $marks->set($this->alice, $target, 'like', true);
        self::assertTrue($marks->has($this->alice, $target, 'agenda'));
        self::assertFalse($marks->has($this->alice, $first->id, 'agenda'));
        self::assertSame('agenda', $this->s->connection->fetchOne('SELECT kind FROM personal_selection'));
        $state = $marks->states($this->alice, [$target, $other]);
        self::assertTrue($state[$target->key()]->favorite);
        self::assertFalse($state[$other->key()]->favorite);
        $items = $this->items($this->alice);
        self::assertCount(1, $items);
        self::assertTrue($target->sameAs($items[0]->target));
        $marks->set($this->alice, $first->id, 'like', true);
        $marks->set($this->alice, $other, 'like', true);
        $marks->clearFavorite($this->alice, $target, true);
        $cleared = $marks->states($this->alice, [$target, $other]);
        self::assertFalse($cleared[$target->key()]->favorite);
        self::assertFalse($cleared[$target->key()]->publicationFavorite);
        self::assertTrue($cleared[$other->key()]->favorite);
    }

    public function testAnUnreadableIntermediateProgrammeCannotAuthorizeANewExactPathMark(): void
    {
        $api = $this->factory->resources();
        $outer = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Outer programme', 'marks-outer',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $inner = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', 'Inner programme', 'marks-inner',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        );
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Public nested entry',
                'marks-nested-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(0),
                context: $inner->id,
                contextVersion: '1',
            ),
        );
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($outer->id, $inner->id, offsetDays: 0),
            '1',
        );
        $run = Identity::create();
        $this->factory->programmeRuns()->start($this->alice, $run, $outer->id, '2026-11-01', 'Europe/Berlin');
        $items = $this->items($this->alice);
        self::assertCount(1, $items);
        $target = $items[0]->target;
        self::assertCount(2, $target->path->segments ?? []);
        $marks = $this->factory->personalMarks();
        $marks->set($this->alice, $target, 'like', true);
        $api->collections->update(
            $this->s->owner,
            $inner->id,
            $this->s->version($inner->id),
            CollectionPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertNotNull($api->find($this->alice, $entry->id));
        self::assertCount(0, $this->items($this->alice));
        $this->refused(fn() => $marks->set($this->alice, $target, 'like', true), 'resource.not_found');
        $marks->set($this->alice, $target, 'like', false);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
    }

    public function testPageStateUsesOneSelectionQueryAndNoTimeOrTextPayloadReads(): void
    {
        $targets = [];
        $marks = $this->factory->personalMarks();
        for ($index = 0; $index < 10; ++$index) {
            $target = $this->target($this->s->event('batch-event-' . $index)->id);
            $targets[] = $target;
            if (0 === $index % 2) {
                $marks->set($this->alice, $target, 'like', true);
            }
        }
        $marks->set($this->alice, $targets[1]->publication, 'like', true);
        $marks->set($this->alice, $targets[1]->publication, 'ignore', true);
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries);
        try {
            $recorded = (new CoreFactory($connection, $this->s->accounts->clock))->personalMarks();
            $states = $recorded->states($this->alice, $targets);
            self::assertCount(10, $states);
            self::assertCount(5, array_filter($states, static fn($state): bool => $state->favorite));
            self::assertTrue($states[$targets[1]->key()]->publicationFavorite);
            self::assertTrue($states[$targets[1]->key()]->publicationIgnored);
            self::assertFalse($states[$targets[1]->key()]->favorite);
            self::assertFalse($states[$targets[1]->key()]->ignored);
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM personal_selection s'),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'WHERE p.public_uuid IN'),
                ),
            );
            self::assertFalse(
                array_any(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'publication_text')
                        || str_contains(
                            $sql,
                            'occurrence_override',
                        )
                        || str_contains($sql, 'parameters'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testWholeAndExactMarksRemainIndependentAndUseCurrentOwnReadAuthority(): void
    {
        $event = $this->s->event();
        $target = $this->target($event->id);
        $whole = SelectionTarget::publication($event->id);
        $marks = $this->factory->personalMarks();
        $marks->set($this->alice, $whole, 'like', true);
        $marks->set($this->alice, $target, 'like', true);
        $marks->set($this->alice, $target, 'like', false);
        $state = $marks->states($this->alice, [$whole, $target]);
        self::assertTrue($state[$whole->key()]->favorite);
        self::assertFalse($state[$whole->key()]->publicationFavorite);
        self::assertFalse($state[$target->key()]->favorite);
        self::assertTrue($state[$target->key()]->publicationFavorite);
        self::assertCount(1, $this->items($this->alice));
        $marks->set($this->alice, $target, 'ignore', true);
        $marks->set($this->alice, $whole, 'ignore', true);
        $marks->set($this->alice, $whole, 'ignore', false);
        self::assertTrue($marks->states($this->alice, [$target])[$target->key()]->ignored);
        self::assertCount(0, $this->items($this->alice));
        $marks->set($this->alice, $target, 'ignore', false);
        self::assertCount(1, $this->items($this->alice));
        $bob = $this->s->accounts->active('ScopeBob', 'scope-bob@example.invalid');
        self::assertFalse($marks->states($bob, [$target])[$target->key()]->publicationFavorite);
        $this->factory->resources()->entries->update(
            $this->s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        self::assertFalse($marks->states($this->alice, [$target])[$target->key()]->publicationFavorite);
        $marks->set($this->alice, $whole, 'like', false);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
    }

    public function testExplicitFavoriteClearRemovesBothRequestedScopesWithoutChangingOtherMarksOrUsers(): void
    {
        $one = $this->s->event('clear-both-scopes');
        $other = $this->s->event('keep-other-favorite');
        $target = $this->target($one->id);
        $marks = $this->factory->personalMarks();
        $marks->set($this->alice, $one->id, 'like', true);
        $marks->set($this->alice, $target, 'like', true);
        $marks->set($this->alice, $target, 'ignore', true);
        $marks->set($this->alice, $other->id, 'like', true);
        $bob = $this->s->accounts->active('ClearBob', 'clear-bob@example.invalid');
        $marks->set($bob, $target, 'like', true);
        $marks->clearFavorite($this->alice, $target);
        self::assertFalse($marks->has($this->alice, $target, 'like'));
        self::assertTrue($marks->has($this->alice, $one->id, 'like'));
        $marks->set($this->alice, $target, 'like', true);
        $marks->clearFavorite($this->alice, $target, true);
        $marks->clearFavorite($this->alice, $target, true);
        $state = $marks->states($this->alice, [$target])[$target->key()];
        self::assertFalse($state->favorite);
        self::assertFalse($state->publicationFavorite);
        self::assertTrue($state->ignored);
        self::assertTrue($marks->has($this->alice, $other->id, 'like'));
        self::assertTrue($marks->has($bob, $target, 'like'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $this->alice = $this->s->accounts->active('MarkAlice', 'mark-alice@example.invalid');
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
