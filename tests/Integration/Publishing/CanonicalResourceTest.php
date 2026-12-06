<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\Collection;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\Entry as Content;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\TypedTextPatch;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use TypeError;

/** Canonical client tasks against current Core transactions; no transport-side kind or authority policy. */
final class CanonicalResourceTest extends TestCase
{
    private PublicationScenario $s;
    private CalendifyApi $api;

    public function testEntryAndCollectionCreationReadsAndEditsEnforceTheResourceKindWithoutChangingIdentity(): void
    {
        $entry = $this->api->entries->create($this->s->owner, $this->eventDraft());
        $collection = $this->api->collections->create($this->s->owner, $this->collectionDraft());
        self::assertInstanceOf(Content::class, $this->api->entries->get(null, $entry->id));
        self::assertInstanceOf(Collection::class, $this->api->collections->get(null, $collection->id));
        self::assertNull($this->api->entries->get($this->s->owner, $collection->id));
        self::assertNull($this->api->collections->get($this->s->owner, $entry->id));
        $this->rejected(
            fn() => $this->api->entries->update(
                $this->s->owner,
                $collection->id,
                '1',
                EntryPatch::in('en')->withTitle('Wrong resource'),
            ),
            'resource.not_found',
        );
        $this->rejected(
            fn() => $this->api->collections->update(
                $this->s->owner,
                $entry->id,
                '1',
                CollectionPatch::in('en')->withTitle('Wrong resource'),
            ),
            'resource.not_found',
        );
        self::assertSame('1', $this->s->version($entry->id));
        self::assertSame('1', $this->s->version($collection->id));
        $changed = $this->api->entries->update(
            $this->s->owner,
            $entry->id,
            '1',
            EntryPatch::in('en')->withTitle('Updated event'),
        );
        self::assertSame((string) $entry->id, (string) $changed->id);
        self::assertSame('Updated event', $this->api->entries->get(null, $entry->id)?->title);
        $this->rejected(
            fn() => $this->api->entries->update(
                $this->s->owner,
                $entry->id,
                '1',
                EntryPatch::in('en')->withTitle('Stale'),
            ),
            'write.precondition_failed',
        );
    }

    private function eventDraft(): PublicationDraft
    {
        return new PublicationDraft(
            $this->s->publisher,
            'calendify.event',
            'en',
            'Canonical event',
            'canonical-event',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            'published',
            FixedTimeDefinition::date('2026-11-01'),
        );
    }

    private function collectionDraft(
        string $type = 'calendify.calendar',
        string $slug = 'canonical-calendar',
    ): PublicationDraft {
        $schema = 'calendify.programme' === $type ? 'programme' : 'calendar';

        return new PublicationDraft(
            $this->s->publisher, $type, 'en', 'Canonical collection', $slug,
            '{"schema":"urn:calendify:payload:collection-' . $schema . ':1","data":{}}', 'public', 'published',
        );
    }

    private function rejected(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core rejection.');
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testWrongResourceCreationAndDeletionHaveNoEffects(): void
    {
        $count = $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication');
        $this->rejected(fn() => $this->api->entries->create($this->s->owner, $this->collectionDraft()),
            'resource.kind_mismatch');
        $this->rejected(fn() => $this->api->collections->create($this->s->owner, $this->eventDraft()),
            'resource.kind_mismatch');
        self::assertSame($count, $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        $collection = $this->api->collections->create($this->s->owner, $this->collectionDraft());
        $this->rejected(fn() => $this->api->entries->planDeletion($this->s->owner, $collection->id),
            'resource.not_found');
        $this->rejected(fn() => $this->api->entries->deleteOne($this->s->owner, $collection->id, '1'),
            'resource.not_found');
        self::assertNotNull($this->api->collections->get(null, $collection->id));
        self::assertSame('1', $this->s->version($collection->id));
    }

    public function testPublicEntryInventoryRequiresReadAccessOnlyAndRetainsDistinctPlacementsWithoutTemporalExpansion(
    ): void {
        $parent = $this->api->collections->create(
            $this->s->owner,
            $this->collectionDraft('calendify.programme', 'programme'),
        );
        $entry = $this->api->entries->create($this->s->owner, $this->eventDraft());
        $hidden = $this->s->event('private-entry', 'private');
        $nested = $this->api->collections->create(
            $this->s->owner,
            $this->collectionDraft('calendify.programme', 'nested-programme'),
        );
        $expected = [];
        foreach ([$hidden->id, $entry->id, $nested->id, $entry->id] as $child) {
            $write = $this->api->collections->attach(
                $this->s->owner,
                Identity::create(),
                new MembershipDraft($parent->id, $child),
                $this->s->version($parent->id),
            );
            if ((string) $child === (string) $entry->id) {
                $expected[] = (string) $write->id;
            }
        }
        sort($expected);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $read = (new CoreFactory($connection, $this->s->accounts->clock))->resources()->collections;
            $first = $read->entries(null, $parent->id, limit: 1);
            self::assertCount(1, $first->items);
            self::assertSame($expected[0], (string) $first->items[0]->id);
            self::assertSame($expected[0], $first->next);
            $last = $read->entries(null, $parent->id, after: Identity::fromString($first->next), limit: 1);
            self::assertSame($expected[1], (string) $last->items[0]->id);
            self::assertSame((string) $entry->id, (string) $last->items[0]->child->id);
            self::assertNull($last->next);
            self::assertFalse($first->items[0]->canRemove);
            self::assertFalse($first->items[0]->canDelete);
            self::assertStringNotContainsString((string) $hidden->id, serialize([$first, $last]));
            self::assertStringNotContainsString((string) $nested->id, serialize([$first, $last]));
            self::assertFalse(
                array_any(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM time_rule')
                        || str_contains(
                            $sql,
                            'SELECT attributes',
                        )
                        || str_contains($sql, 'summary,body'),
                ),
            );
        } finally {
            $connection->close();
        }
        $this->api->collections->remove(
            $this->s->owner,
            $parent->id,
            Identity::fromString($expected[0]),
            $this->s->version($parent->id),
        );
        self::assertNotNull($this->api->entries->get(null, $entry->id));
        self::assertCount(1, $this->api->collections->entries(null, $parent->id)->items);
    }

    public function testPrivateRootsAndChildrenAndWrongRootKindsDoNotExposeAuthoredRelationships(): void
    {
        $private = $this->s->calendar('private-root', 'private');
        $event = $this->s->event();
        $this->api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($private->id, $event->id),
            '1',
        );
        $this->rejected(fn() => $this->api->collections->entries(null, $private->id), 'resource.not_found');
        $this->rejected(fn() => $this->api->collections->entries(null, $event->id), 'resource.not_found');
        self::assertCount(1, $this->api->collections->entries($this->s->owner, $private->id)->items);
        $this->rejected(fn() => $this->api->entries->context(null, $private->id), 'resource.not_found');
        $this->rejected(fn() => $this->api->collections->context(null, $event->id), 'resource.not_found');
    }

    public function testPublicationStateReadsOnlyAdmittedMetadataAndAggregateUpdateKeepsAuthoredIdentityAndPayload(
    ): void {
        $entry = $this->api->entries->create($this->s->owner, $this->eventDraft());
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $configuredApi = (new CoreFactory($connection, $this->s->accounts->clock))->resources();
            $states = $configuredApi->publications;
            $state = $states->get(null, $entry->id);
            self::assertNotNull($state);
            self::assertSame((string) $entry->id, (string) $state->id);
            self::assertSame('public', $state->visibility);
            self::assertSame('published', $state->state);
            self::assertSame(['id', 'version', 'visibility', 'state'], array_keys(get_object_vars($state)));
            self::assertFalse(
                array_any(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM time_rule')
                        || str_contains(
                            $sql,
                            'SELECT attributes',
                        )
                        || str_contains($sql, 'publication_id,locale,title'),
                ),
            );
            $before = $this->api->entries->get($this->s->owner, $entry->id);
            self::assertNotNull($before);
            $write = $configuredApi->entries->update(
                $this->s->owner,
                $entry->id,
                $state->version,
                EntryPatch::in('en')->withVisibility('private')->withState('published'),
            );
            self::assertSame((string) $entry->id, (string) $write->id);
            self::assertSame('2', $write->version);
            self::assertNull($states->get(null, $entry->id));
            $after = $this->api->entries->get($this->s->owner, $entry->id);
            self::assertNotNull($after);
            self::assertSame($before->payload, $after->payload);
            self::assertSame($before->title, $after->title);
            self::assertSame($before->rules, $after->rules);
            self::assertSame('private', $states->get($this->s->owner, $entry->id)?->visibility);
            $this->rejected(
                fn() => $configuredApi->entries->update(
                    $this->s->owner,
                    $entry->id,
                    $state->version,
                    EntryPatch::in('en')->withVisibility('public')->withState('published'),
                ),
                'write.precondition_failed',
            );
        } finally {
            $connection->close();
        }
    }

    public function testAggregateStateWritePreservesBlindManagementWithoutDisclosingStateRead(): void
    {
        $entry = $this->s->event(visibility: 'private');
        $manager = $this->s->editor('StateManager', ['event.manage']);
        $states = (new CoreFactory($this->s->connection, $this->s->accounts->clock))->resources()->publications;
        self::assertNull($states->get($manager, $entry->id));
        $version = $states->currentVersion($manager, $entry->id);
        $write = $this->api->entries->update(
            $manager,
            $entry->id,
            $version->version,
            EntryPatch::in('en')->withVisibility('private')->withState('draft'),
        );
        self::assertSame('2', $write->version);
        self::assertNull($states->get($manager, $entry->id));
        self::assertNull($this->api->entries->get($manager, $entry->id));
        self::assertSame('draft', $states->get($this->s->owner, $entry->id)?->state);
    }

    public function testGroupedPatchPreservesOmittedFieldsAndOtherLocalesWithOneVersionAdvance(): void
    {
        $entry = $this->api->entries->create($this->s->owner, $this->eventDraft());
        $entry = $this->api->entries->update(
            $this->s->owner,
            $entry->id,
            $entry->version,
            TypedTextPatch::entry(new PublicationText('en', 'Original title', 'Original summary', 'Original body')),
        );
        $before = $this->api->entries->get($this->s->owner, $entry->id);
        $changed = $this->api->entries->update(
            $this->s->owner,
            $entry->id,
            $entry->version,
            EntryPatch::in('en')->withTitle('Changed title')->withSummary('')->withWebsite(
                'https://example.invalid/event',
            ),
        );
        self::assertSame((string) ((int) $entry->version + 1), $changed->version);
        $view = $this->api->entries->get($this->s->owner, $entry->id);
        self::assertNotNull($view);
        self::assertSame('Changed title', $view->title);
        self::assertSame('', $view->summary);
        self::assertSame('Original body', $view->body);
        self::assertSame('https://example.invalid/event', $view->website);
        self::assertSame($before?->payload, $view->payload);
        self::assertSame($before?->rules, $view->rules);
        $this->rejected(fn()
            => $this->api->entries->update(
                $this->s->owner,
                $entry->id,
                $entry->version,
                EntryPatch::in('en')->withBody('Stale overwrite'),
            ), 'write.precondition_failed');
        $this->rejected(fn()
            => $this->api->entries->update(
                $this->s->owner,
                $entry->id,
                $changed->version,
                EntryPatch::in('de')->withSummary('No copied fallback'),
            ), 'publication.invalid_text');
        self::assertSame($changed->version, $this->s->version($entry->id));
        $translated = $this->api->entries->update(
            $this->s->owner,
            $entry->id,
            $changed->version,
            EntryPatch::in('de')->withTitle('Deutscher Titel')->withoutSummary(),
        );
        self::assertSame('Deutscher Titel', $this->api->entries->get($this->s->owner, $entry->id, 'de')?->title);
        self::assertSame('Changed title', $this->api->entries->get($this->s->owner, $entry->id, 'en')?->title);
        self::assertSame('', $this->api->entries->get($this->s->owner, $entry->id, 'en')?->summary);
        $cleared = $this->api->entries->update(
            $this->s->owner,
            $entry->id,
            $translated->version,
            EntryPatch::in('en')->withoutSummary()->withoutBody()->withoutWebsite(),
        );
        $view = $this->api->entries->get($this->s->owner, $entry->id);
        self::assertNull($view?->summary);
        self::assertNull($view?->body);
        self::assertNull($view?->website);
        self::assertSame('Changed title', $view?->title);
        self::assertSame(
            $cleared->version,
            $this->api->entries->update(
                $this->s->owner,
                $entry->id,
                $cleared->version,
                EntryPatch::in('en'),
            )->version,
        );
    }

    public function testGroupedPatchRollsBackEarlierMembersOnLaterDenialAndRetainsBlindManagement(): void
    {
        $entry = $this->s->event(visibility: 'private');
        $manager = $this->s->editor('PatchManager', ['event.manage']);
        $this->rejected(fn()
            => $this->api->entries->update(
                $manager,
                $entry->id,
                $entry->version,
                EntryPatch::in('en')->withTitle('Must roll back')->withWebsite('https://example.invalid/denied'),
            ), 'access.denied');
        self::assertSame($entry->version, $this->s->version($entry->id));
        self::assertSame('Invented event', $this->api->entries->get($this->s->owner, $entry->id)?->title);
        self::assertNull($this->api->entries->get($manager, $entry->id));
        $write = $this->api->entries->update(
            $manager,
            $entry->id,
            $entry->version,
            EntryPatch::in('en')->withTitle('Blind authorized edit'),
        );
        self::assertSame('2', $write->version);
        self::assertNull($this->api->entries->get($manager, $entry->id));
        self::assertSame('Blind authorized edit', $this->api->entries->get($this->s->owner, $entry->id)?->title);
        $collection = $this->api->collections->create($this->s->owner, $this->collectionDraft());
        self::assertFalse((new ReflectionClass(CollectionPatch::class))->hasMethod('withWebsite'));
        self::assertFalse((new ReflectionClass(CollectionPatch::class))->hasMethod('withoutWebsite'));
        self::assertSame(
            'Canonical collection',
            $this->api->collections->get($this->s->owner, $collection->id)?->title,
        );
        self::assertSame($collection->version, $this->s->version($collection->id));
        $this->rejected(fn()
            => $this->api->entries->update(
                $this->s->owner,
                $collection->id,
                $collection->version,
                EntryPatch::in('en')->withTitle('Wrong family'),
            ), 'resource.not_found');
    }

    public function testObjectUpdateSavesMetadataAndTimeWithOneVersionAndRetainsTheSeries(): void
    {
        $entry = $this->api->entries->create($this->s->owner, $this->eventDraft());
        $before = $this->api->entries->get($this->s->owner, $entry->id);
        $time = FixedTimeDefinition::date('2026-11-12', '2026-11-13');
        $patch = EntryPatch::in('en')->withTitle('Common saved event')->withSummary('Together')->withBody(
            'One object update',
        )->withWebsite('https://example.invalid/event')->withVisibility('registered')->withState('published')
            ->withFixedTime($time)->withLocation(new LocationDetails('Invented venue', city: 'Invented city'))
            ->withContentDetails(new ContentDetails('tentative', 'de'))->withPayload(
                '{"schema":"urn:calendify:payload:content-event:1","data":{"ticketUrl":"https://example.invalid/tickets"}}',
            );
        $write = $this->api->entries->update($this->s->owner, $entry->id, $entry->version, $patch);
        self::assertSame('2', $write->version);
        $after = $this->api->entries->get($this->s->owner, $entry->id);
        self::assertNotNull($after);
        self::assertSame('Common saved event', $after->title);
        self::assertSame('Together', $after->summary);
        self::assertSame('One object update', $after->body);
        self::assertSame('https://example.invalid/event', $after->website);
        self::assertSame('Invented venue', $after->location?->details->label);
        self::assertNotNull($after->details);
        self::assertSame('tentative', $after->details->eventStatus);
        self::assertSame('de', $after->details->spokenLocale);
        self::assertJsonStringEqualsJsonString($patch->values()['payload'], $after->payload);
        self::assertSame($before?->rules[0]['id'], $after->rules[0]['id']);
        self::assertSame('2026-11-12', $after->rules[0]['startDate']);
        self::assertNull($this->api->entries->get(null, $entry->id));
        self::assertSame(
            $write->version,
            $this->api->entries->update($this->s->owner, $entry->id, $write->version, $patch)->version,
        );
        $this->rejected(fn() => $this->api->entries->update($this->s->owner, $entry->id, $entry->version, $patch),
            'write.precondition_failed');
    }

    public function testInitialMetadataSurvivesScalarEditAndReplacementIsAtomicAndStrict(): void
    {
        $entry = $this->api->entries->create($this->s->owner, $this->eventDraft());
        $before = $this->api->entries->get($this->s->owner, $entry->id);
        self::assertNotNull($before);
        $write = $this->api->entries->update(
            $this->s->owner,
            $entry->id,
            $entry->version,
            EntryPatch::in('en')->withTitle('Keep old metadata'),
        );
        self::assertSame($before->payload, $this->api->entries->get($this->s->owner, $entry->id)?->payload);
        $payload = '{"schema":"urn:calendify:payload:content-event:1","data":{"locationType":"physicalAndVirtual","virtualLocationName":"Invented online room","virtualLocationUrl":"https://example.invalid/join"}}';
        $patch = EntryPatch::in('en')->withTitle('Hybrid metadata')->withPayload($payload);
        $next = $this->api->entries->update($this->s->owner, $entry->id, $write->version, $patch);
        $view = $this->api->entries->get(null, $entry->id);
        self::assertNotNull($view);
        self::assertJsonStringEqualsJsonString($payload, $view->payload);
        self::assertSame($before->rules, $view->rules);
        self::assertSame((int) $write->version + 1, (int) $next->version);
        self::assertSame(
            $next->version,
            $this->api->entries->update($this->s->owner, $entry->id, $next->version, $patch)->version,
        );
        $unsafe = str_replace('https://example.invalid/join', 'javascript:alert(1)', $payload);
        $this->rejected(fn()
            => $this->api->entries->update(
                $this->s->owner,
                $entry->id,
                $next->version,
                EntryPatch::in('en')->withTitle('Must roll back')->withPayload($unsafe),
            ), 'payload.invalid');
        $this->rejected(
            fn() => $this->api->entries->update(
                $this->s->owner,
                $entry->id,
                $next->version,
                EntryPatch::in('en')->withPayload($unsafe),
            ),
            'payload.invalid',
        );
        $after = $this->api->entries->get(null, $entry->id);
        self::assertNotNull($after);
        self::assertSame('Hybrid metadata', $after->title);
        self::assertSame($view->payload, $after->payload);
        self::assertSame($next->version, $after->version);
    }

    public function testReadableObjectNoopDoesNotWriteOrInvalidateButBlindAcknowledgementsStayOpaque(): void
    {
        $entry = $this->s->event(visibility: 'private');
        $view = $this->api->entries->get($this->s->owner, $entry->id);
        self::assertNotNull($view);
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $api = (new CoreFactory($connection, $this->s->accounts->clock))->resources();
            $patch = EntryPatch::in('en')->withTitle($view->title);
            $patch = null === $view->summary ? $patch->withoutSummary() : $patch->withSummary($view->summary);
            $patch = null === $view->body ? $patch->withoutBody() : $patch->withBody($view->body);
            $patch = null === $view->website ? $patch->withoutWebsite() : $patch->withWebsite($view->website);
            $patch = $patch
                ->withoutLocation()->withVisibility('private')->withState('published')->withPayload($view->payload)
                ->withFixedTime(FixedTimeDefinition::date('2026-11-01'));
            if (null !== $view->details) {
                $patch = $patch->withContentDetails($view->details);
            }
            self::assertSame(
                $entry->version,
                $api->entries->update($this->s->owner, $entry->id, $entry->version, $patch)->version,
            );
            self::assertSame([],
                array_values(
                    array_filter(
                        $recording->statements,
                        static fn(string $sql): bool => 1 === preg_match('/\A\s*(?:INSERT|UPDATE|DELETE)\b/i', $sql),
                    ),
                ));
            self::assertSame($view->rules, $api->entries->get($this->s->owner, $entry->id)?->rules);
        } finally {
            $connection->close();
        }
        $manager = $this->s->editor('NoopBlindManager', ['event.manage']);
        $sameTitle = EntryPatch::in('en')->withTitle($view->title);
        $one = $this->api->entries->update($manager, $entry->id, $entry->version, $sameTitle);
        $two = $this->api->entries->update($manager, $entry->id, $one->version, $sameTitle);
        self::assertSame('2', $one->version);
        self::assertSame('3', $two->version);
        self::assertNull($this->api->entries->get($manager, $entry->id));
    }

    public function testCollectionUpdateRejectsAnEntryPatchBeforeChangingTheAggregate(): void
    {
        $collection = $this->api->collections->create($this->s->owner, $this->collectionDraft());
        $before = $this->api->collections->get($this->s->owner, $collection->id);
        try {
            (new ReflectionMethod($this->api->collections, 'update'))->invoke(
                $this->api->collections,
                $this->s->owner,
                $collection->id,
                $collection->version,
                EntryPatch::in('en')->withTitle('Must roll back')->withFixedTime(
                    FixedTimeDefinition::date('2026-11-12'),
                ),
            );
            self::fail('The other aggregate patch must be rejected by the PHP contract.');
        } catch (TypeError $failure) {
            self::assertStringContainsString('CollectionPatch', $failure->getMessage());
        }
        self::assertEquals($before, $this->api->collections->get($this->s->owner, $collection->id));
        self::assertSame($collection->version, $this->s->version($collection->id));
    }

    public function testBlindTimeUpdatesCannotProbeEqualityThroughAnAuthoredException(): void
    {
        $entry = $this->s->event(visibility: 'private');
        $rule = $this->s->connection->fetchOne(
            'SELECT id FROM time_rule WHERE content_id=?',
            [$this->s->internal($entry->id)],
        );
        $this->s->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:invented:future-override:99","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $manager = $this->s->editor('BlindTimeManager', ['event.manage']);
        foreach (['2026-11-01', '2026-11-02'] as $date) {
            $this->rejected(fn()
                => $this->api->entries->update(
                    $manager,
                    $entry->id,
                    $entry->version,
                    EntryPatch::in('en')->withTitle('Must roll back')->withFixedTime(FixedTimeDefinition::date($date)),
                ), 'time.authored_exceptions_require_resolution');
        }
        self::assertSame($entry->version, $this->s->version($entry->id));
        self::assertSame('Invented event', $this->api->entries->get($this->s->owner, $entry->id)?->title);
        self::assertNull($this->api->entries->get($manager, $entry->id));
    }

    public function testCanonicalListsKeepFamilyPublisherTypePrivacyAndContinuationInCore(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $query = new CatalogueQuery();
        $this->rejected(fn() => $this->api->entries->list(null, $query), 'capability.unavailable');
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('canonical-list-key-', 3)));
        $publisher = $api->accounts->createManaged($this->s->owner, 'Public listed publisher', Visibility::Public)->id;
        $entryDraft = static fn(string $slug, string $visibility = 'public'): PublicationDraft => new PublicationDraft(
            $publisher,
            'calendify.event',
            'en',
            'Listed event',
            $slug,
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            $visibility,
            'published',
            FixedTimeDefinition::date('2026-11-01'),
        );
        $collectionDraft = static fn(
            string $slug,
            string $type = 'calendar',
            string $visibility = 'public',
        ): PublicationDraft => new PublicationDraft(
            $publisher, 'calendify.' . $type, 'en', 'Listed collection', $slug,
            '{"schema":"urn:calendify:payload:collection-' . $type . ':1","data":{}}', $visibility, 'published',
        );
        $event = $api->entries->create($this->s->owner, $entryDraft('listed-event'));
        $hiddenEvent = $api->entries->create($this->s->owner, $entryDraft('hidden-listed-event', 'private'));
        $calendar = $api->collections->create($this->s->owner, $collectionDraft('listed-calendar'));
        $api->collections->create($this->s->owner, $collectionDraft('hidden-listed-calendar', visibility: 'private'));
        $programme = $api->collections->create($this->s->owner, $collectionDraft('listed-programme', 'programme'));
        $this->s->event('other-publisher-entry');
        $this->rejected(fn() => $api->entries->list(null, new CatalogueQuery(publisher: $this->s->publisher)),
            'resource.not_found');
        $events = $api->entries->list(null, new CatalogueQuery(publisher: $publisher, type: 'calendify.event'));
        self::assertSame(1, $events->total);
        self::assertSame([(string) $event->id],
            array_map(static fn($item): string => (string) $item->id, $events->items));
        self::assertSame(2, $api->entries->list($this->s->owner, new CatalogueQuery(publisher: $publisher))->total);
        $selection = new CatalogueQuery(kind: 'content', publisher: $publisher, sort: 'newest', pageSize: 1);
        $first = $api->collections->list(null, $selection);
        self::assertSame(2, $first->total);
        self::assertCount(1, $first->items);
        self::assertNotNull($first->nextCursor);
        $next = $api->collections->list(
            null,
            new CatalogueQuery(publisher: $publisher, sort: 'newest', pageSize: 1, cursor: $first->nextCursor),
        );
        self::assertSame(2, $next->total);
        self::assertCount(1, $next->items);
        self::assertNull($next->nextCursor);
        $ids = [(string) $first->items[0]->id, (string) $next->items[0]->id];
        $expected = [(string) $calendar->id, (string) $programme->id];
        sort($ids);
        sort($expected);
        self::assertSame($expected, $ids);
        $onlyCalendars = $api->collections->list(
            null,
            new CatalogueQuery(type: 'calendify.calendar', publisher: $publisher),
        );
        self::assertSame([(string) $calendar->id],
            array_map(static fn($item): string => (string) $item->id, $onlyCalendars->items));
        self::assertNotContains(
            (string) $hiddenEvent->id,
            array_map(static fn($item): string => (string) $item->id, $events->items),
        );
    }

    public function testContextListsSelectCanonicalCollectionsBeforePagingAndRequireIndependentRootAndChildReadAccess(
    ): void {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('canonical-context-key-', 3)));
        $event = $this->s->event('context-list-event');
        $other = $this->s->event('other-context-list-event');
        $private = $this->s->event('private-context-list-event', 'private');
        $schedule = function (Identity $context, string $slug, string $visibility = 'public') use ($api,
        ): PublicationRevision {
            return $api->collections->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.schedule',
                    'en',
                    'Context schedule',
                    $slug,
                    '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                    $visibility,
                    'published',
                    context: $context,
                    contextVersion: $api->entries->currentVersion($this->s->owner, $context)->version,
                ),
            );
        };
        $one = $schedule($event->id, 'one-context-schedule');
        $two = $schedule($event->id, 'two-context-schedule');
        $schedule($event->id, 'private-child-schedule', 'private');
        $schedule($other->id, 'other-context-schedule');
        $underPrivate = $schedule($private->id, 'public-child-private-context');
        $query = new CatalogueQuery(type: 'calendify.schedule', context: $event->id, pageSize: 1);
        $page = $api->collections->list(null, $query);
        self::assertSame(2, $page->total);
        self::assertCount(1, $page->items);
        self::assertNotNull($page->nextCursor);
        $nextQuery = new CatalogueQuery(
            type: 'calendify.schedule',
            context: $event->id,
            pageSize: 1,
            cursor: $page->nextCursor,
        );
        $next = $api->collections->list(null, $nextQuery);
        self::assertSame(2, $next->total);
        self::assertNull($next->nextCursor);
        $ids = [(string) $page->items[0]->id, (string) $next->items[0]->id];
        sort($ids);
        $expected = [(string) $one->id, (string) $two->id];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertSame(3, $api->collections->list($this->s->owner, $query)->total);
        self::assertNotNull($api->collections->get(null, $underPrivate->id));
        $this->rejected(fn() => $api->collections->list(null, new CatalogueQuery(context: $private->id)),
            'resource.not_found');
        $this->rejected(fn() => $api->collections->list(null, new CatalogueQuery(context: Identity::create())),
            'resource.not_found');
        $this->rejected(fn() => $api->collections->list(null, new CatalogueQuery(context: $one->id)),
            'catalogue.invalid_context_scope');
        $this->rejected(fn() => $api->entries->list(null, $query), 'catalogue.invalid_context_scope');
        $state = $api->collections->currentVersion($this->s->owner, $one->id);
        $api->collections->update(
            $this->s->owner,
            $one->id,
            $state->version,
            CollectionPatch::in('en')->withTitle('Changed visible schedule'),
        );
        $this->rejected(fn() => $api->collections->list(null, $nextQuery), 'cursor.context_changed');
        self::assertSame(2, $api->collections->list(null, $query)->total);
    }

    public function testDirectOwnerListsRemainPrivateAndDistinctFromPublisherOwnershipWithoutRequiringManagement(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('canonical-owner-key-', 3)));
        $first = $this->s->event('first-direct-owner-entry');
        $second = $this->s->event('second-direct-owner-entry');
        $bob = $this->s->accounts->active('ListBob', 'list.bob@example.invalid');
        $charlie = $this->s->accounts->active('ListCharlie', 'list.charlie@example.invalid');
        $unrelated = $this->s->accounts->active('ListReader', 'list.reader@example.invalid');
        self::assertNotNull($api->ownership);
        $share = function (Identity $entry, AuthenticatedAccount $recipient, string $name) use ($api,
        ): AuthenticatedAccount {
            $target = new OwnershipTarget('publication', $entry);
            $state = $api->ownership->state($this->s->owner, $target);
            $offer = $api->ownership->propose(
                $this->s->owner,
                $target,
                $state->version,
                $state->resourceVersion,
                $recipient->id,
            );
            $api->ownership->accept($recipient, $offer->id, $offer->version);

            return $this->s->accounts->login->password($name, TestAccounts::PASSWORD, $this->s->accounts->address);
        };
        $bob = $share($first->id, $bob, 'ListBob');
        $bob = $share($second->id, $bob, 'ListBob');
        $charlie = $share($first->id, $charlie, 'ListCharlie');
        $query = new CatalogueQuery(owner: $bob->id);
        self::assertSame(2, $api->entries->list($this->s->owner, $query)->total);
        self::assertSame(2, $api->entries->list($bob, $query)->total);
        self::assertSame([(string) $first->id],
            array_map(static fn($item): string => (string) $item->id, $api->entries->list($charlie, $query)->items));
        self::assertSame(0, $api->entries->list($unrelated, $query)->total);
        self::assertSame(0, $api->entries->list($this->s->admin, $query)->total);
        self::assertNotNull($api->entries->get($unrelated, $first->id));
        self::assertSame(
            0,
            $api->entries->list($this->s->owner, new CatalogueQuery(owner: $this->s->owner->id))->total,
        );
        self::assertSame(2, $api->entries->list($this->s->owner, new CatalogueQuery(personal: 'owned'))->total);
        self::assertSame(0, $api->collections->list($bob, $query)->total);
        self::assertSame(0, $api->entries->list($this->s->owner, new CatalogueQuery(owner: Identity::create()))->total);
        $this->rejected(fn() => $api->entries->list(null, $query), 'catalogue.personal_authentication_required');
        $page = $api->entries->list($bob, new CatalogueQuery(owner: $bob->id, pageSize: 1));
        self::assertSame(2, $page->total);
        self::assertNotNull($page->nextCursor);
        $next = $api->entries->list($bob, new CatalogueQuery(owner: $bob->id, pageSize: 1, cursor: $page->nextCursor));
        self::assertSame(2, $next->total);
        self::assertNull($next->nextCursor);
        self::assertNotSame((string) $page->items[0]->id, (string) $next->items[0]->id);
    }

    public function testContextListContinuationIgnoresHiddenChildrenAndUnreturnedRootText(): void
    {
        $factory = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $api = $factory->resources(catalogue: $factory->catalogueReader(str_repeat('canonical-context-privacy-', 3)));
        $event = $this->s->event('context-cursor-parent');
        $create = function (string $slug, string $visibility = 'public') use ($api, $event): void {
            $api->collections->create(
                $this->s->owner,
                new PublicationDraft(
                    $this->s->publisher,
                    'calendify.schedule',
                    'en',
                    'Visible schedule',
                    $slug,
                    '{"schema":"urn:calendify:payload:collection-schedule:1","data":{}}',
                    $visibility,
                    'published',
                    context: $event->id,
                    contextVersion: $api->entries->currentVersion($this->s->owner, $event->id)->version,
                ),
            );
        };
        $create('context-cursor-one');
        $create('context-cursor-two');
        $first = $api->collections->list(null, new CatalogueQuery(context: $event->id, pageSize: 1));
        self::assertSame(2, $first->total);
        self::assertNotNull($first->nextCursor);
        $create('context-cursor-hidden', 'private');
        $api->entries->update(
            $this->s->owner,
            $event->id,
            $api->entries->currentVersion($this->s->owner, $event->id)->version,
            EntryPatch::in('en')->withTitle('Root text is not returned by this list'),
        );
        $next = $api->collections->list(
            null,
            new CatalogueQuery(context: $event->id, pageSize: 1, cursor: $first->nextCursor),
        );
        self::assertSame(2, $next->total);
        self::assertCount(1, $next->items);
        self::assertNotSame((string) $first->items[0]->id, (string) $next->items[0]->id);
        self::assertNull($next->nextCursor);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->api = (new CoreFactory($this->s->connection, $this->s->accounts->clock))->resources();
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}
