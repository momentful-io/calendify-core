<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Importing;

use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Operations\Dto\ImportSourceRevision;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Publishing\Value\Relation\EventRelations;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportMediaPlacement;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Importing\ImportGraphs;
use Calendify\Core\Module\Importing\ImportItems;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Orchestration\ImportGraphWorkflow;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

final class ImportItemsTest extends TestCase
{
    private PublicationScenario $base;
    private RecordingOperationLogger $logs;
    private ImportSources $sources;
    private ImportItems $items;
    private ImportSourceRevision $source;
    private ?string $mediaDirectory = null;

    public function testSourceRegistrationIsStableAndCannotRebindItsFormat(): void
    {
        $again = $this->sources->register(
            $this->base->owner,
            $this->base->publisher,
            'invented-source',
            'synthetic.nodes:1',
        );
        self::assertSame((string) $this->source->id, (string) $again->id);
        self::assertSame('1', $again->version);
        self::assertSame(1, $this->rowCount('import_source'));
        self::assertCount(1, $this->logs->matching('import.source_create'));
        $this->denied(
            fn() => $this->sources->register(
                $this->base->owner,
                $this->base->publisher,
                'invented-source',
                'example.other',
            ),
            'import.source_conflict',
        );
    }

    private function rowCount(string $table): int
    {
        return (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    private function denied(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected refusal: ' . $code);
        } catch (DomainException|InvalidArgumentException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testFirstUnchangedAndChangedImportsKeepIdentityAndDoNotClaimSourceCompleteness(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        self::assertSame((string) Identity::forSource($this->source->id, ['event', '12']), (string) $first->id);
        self::assertSame(['1', '2', true], [$first->version, $first->sourceVersion, $first->changed]);
        $same = $this->items->apply($this->base->owner, $this->source->id, '2', $this->event());
        self::assertSame([(string) $first->id, '1', '2', false],
            [(string) $same->id, $same->version, $same->sourceVersion, $same->changed]);
        $changed = $this->items->apply(
            $this->base->owner,
            $this->source->id,
            '2',
            $this->event('Corrected imported title'),
        );
        self::assertSame([(string) $first->id, '2', '3', true],
            [(string) $changed->id, $changed->version, $changed->sourceVersion, $changed->changed]);
        self::assertSame('Corrected imported title', $this->base->publications->get(null, $first->id)?->title);
        self::assertSame(1, $this->rowCount('publication'));
        self::assertSame(1, $this->rowCount('external_identity'));
        self::assertSame(0, $this->rowCount('import_run'));
        self::assertNull($this->base->connection->fetchOne('SELECT last_complete_hash FROM import_source'));
        self::assertCount(2, $this->logs->matching('import.item_apply', 'success'));
    }

    private function event(
        string $title = 'Imported event',
        string $date = '2026-11-01',
        string $feedUid = 'invented-feed-12',
    ): ImportPublication {
        return new ImportPublication(
            'event', '12', new PublicationDraft(
                $this->base->publisher,
                'calendify.event',
                'en',
                $title,
                'import-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date($date),
            ), $feedUid,
        );
    }

    public function testEditorialMetadataParticipatesInChangedOnlyImportsAndUsesTheSharedAssociations(): void
    {
        $s = $this->base;
        $factory = new CoreServices($s->connection, $s->accounts->clock);
        $person = $factory->people()->create($s->owner, $s->publisher, new PersonDetails('Imported speaker'));
        $category = $factory
            ->categories()->create($s->owner, $s->publisher, new CategoryDetails('topic', 'Imported topic'));
        $location = $factory
            ->locations()->create($s->owner, $s->publisher, new LocationDetails(label: 'Imported venue'));
        $definition = static fn(string $website, bool $clear = false): ImportPublication => new ImportPublication(
            'event', 'metadata', new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Imported metadata',
                'imported-metadata',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                website: $website,
                locationId: $location->id,
                people: new PeopleSelection($clear ? [] : [new PersonAssignment($person->id, 'speaker')]),
                categories: new CategorySelection($clear ? [] : [$category->id]),
            ),
        );
        $first = $this->items->apply($s->owner, $this->source->id, '1', $definition('https://example.invalid/first'));
        $view = $s->publications->get(null, $first->id);
        self::assertSame('https://example.invalid/first', $view?->website);
        self::assertSame((string) $location->id, (string) $view->location?->id);
        self::assertCount(1, $view->people);
        self::assertCount(1, $view->categories);
        $same = $this->items->apply(
            $s->owner,
            $this->source->id,
            $first->sourceVersion,
            $definition('https://example.invalid/first'),
        );
        self::assertFalse($same->changed);
        self::assertSame($first->version, $same->version);
        $changed = $this->items->apply(
            $s->owner,
            $this->source->id,
            $same->sourceVersion,
            $definition('https://example.invalid/second', true),
        );
        self::assertTrue($changed->changed);
        self::assertSame((string) $first->id, (string) $changed->id);
        $view = $s->publications->get(null, $first->id);
        self::assertSame('https://example.invalid/second', $view?->website);
        self::assertSame((string) $location->id, (string) $view->location?->id);
        self::assertSame([], $view->people);
        self::assertSame([], $view->categories);
        self::assertFalse(
            $this->items->apply(
                $s->owner,
                $this->source->id,
                $changed->sourceVersion,
                $definition('https://example.invalid/second', true),
            )->changed,
        );
    }

    public function testImportCannotBypassIndependentWebsitePermissionOrSilentlyIgnoreContext(): void
    {
        $s = $this->base;
        $limited = $s->editor('LimitedImport', ['content.import_file', 'event.create', 'event.manage', 'event.publish'],
        );
        $draft = new PublicationDraft(
            $s->publisher,
            'calendify.event',
            'en',
            'Blocked metadata',
            'blocked-metadata',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            'published',
            FixedTimeDefinition::date('2026-11-01'),
            website: 'https://example.invalid/blocked',
        );
        $this->denied(
            fn() => $this->items->apply(
                $limited,
                $this->source->id,
                '1',
                new ImportPublication('event', 'blocked', $draft),
            ),
            'access.denied',
        );
        self::assertSame('1', $this->sources->current($s->owner, $this->source->id)->version);
        $context = $s->calendar('import-context');
        $draft = new PublicationDraft(
            $s->publisher, 'calendify.event', 'en', 'Explicit context', 'explicit-context',
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}', context: $context->id, contextVersion: '1',
        );
        $this->denied(
            fn() => $this->items->apply(
                $s->owner,
                $this->source->id,
                '1',
                new ImportPublication('event', 'context', $draft),
            ),
            'import.context_requires_resolution',
        );
        self::assertSame('1', $this->sources->current($s->owner, $this->source->id)->version);
    }

    public function testImportedTimeChangeKeepsAnIncomingLinkAndWarnsOnlyForTimeEdits(): void
    {
        $b = $this->base;
        $first = $this->items->apply($b->owner, $this->source->id, '1', $this->event(date: '2026-11-02'));
        $entries = (new CoreServices($b->connection, $b->accounts->clock))->resources()->entries;
        $local = $b->event('local-referrer');
        $linked = $entries->update(
            $b->owner,
            $local->id,
            $local->version,
            EntryPatch::in('en')->withRelations(new EventRelations(['follow-up' => [$first->id]])),
        );
        $text = $this->items->apply(
            $b->owner,
            $this->source->id,
            $first->sourceVersion,
            $this->event('Only title changed', '2026-11-02'),
        );
        self::assertSame([], $text->warnings);
        $moved = $this->items->apply(
            $b->owner,
            $this->source->id,
            $text->sourceVersion,
            $this->event('Only title changed', '2026-10-31'),
        );
        self::assertSame(['relation.time_order_changed'], $moved->warnings);
        self::assertSame($linked->version, $b->version($local->id));
        self::assertSame((string) $first->id, (string) $entries->get(null, $local->id)?->relations['follow-up'][0]->id);
        $same = $this->items->apply(
            $b->owner,
            $this->source->id,
            $moved->sourceVersion,
            $this->event('Only title changed', '2026-10-31'),
        );
        self::assertFalse($same->changed);
        self::assertSame([], $same->warnings);
        self::assertSame($moved->version, $same->version);
    }

    public function testAtomicEventTimeWarningsUseOneFrontierAndIdentifyOnlyAffectedWrites(): void
    {
        $b = $this->base;
        $graph = fn(string $key, string $date): ImportGraph => new ImportGraph(
            new ImportPublication(
                'event', $key, new PublicationDraft(
                    $b->publisher,
                    'calendify.event',
                    'en',
                    'Bulk ' . $key,
                    'bulk-' . $key,
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date($date),
                ),
            ),
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $writer = InjectedServices::make(
                ImportGraphs::class,
                [
                    'connection' => $connection,
                    'clock' => $b->accounts->clock,
                    'workflow' => InjectedServices::make(
                        ImportGraphWorkflow::class,
                        [$connection, $b->types, $b->accounts->clock, 1000, 100000, InheritanceScope::SamePublisher],
                    ),
                ],
            );
            $first = $writer->applyAtomic(
                $b->owner,
                $this->source->id,
                '1',
                [$graph('one', '2026-11-02'), $graph('two', '2026-11-02'), $graph('unrelated', '2026-11-02')],
            );
            $entries = (new CoreServices($b->connection, $b->accounts->clock))->resources()->entries;
            $local = $b->event('local-bulk-referrer');
            $entries->update(
                $b->owner,
                $local->id,
                $local->version,
                EntryPatch::in('en')->withRelations(
                    new EventRelations(['follow-up' => [$first->items[0]->id, $first->items[1]->id]]),
                ),
            );
            $changed = [$graph('one', '2026-10-31'), $graph('two', '2026-11-03'), $graph('unrelated', '2026-10-31')];
            $recording->statements = [];
            $moved = $writer->applyAtomic($b->owner, $this->source->id, $first->sourceVersion, $changed);
            self::assertSame([['relation.time_order_changed'], [], []],
                array_map(static fn($write): array => $write->warnings, $moved->items));
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains(
                        $sql,
                        'SELECT from_id,to_id,relation_key FROM publication_link',
                    ),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains(
                        $sql,
                        'SELECT content_id,provider_key,shape,start_date,end_date,start_utc,end_utc,timezone',
                    ),
                ),
            );
            self::assertCount(2, $entries->get(null, $local->id)?->relations['follow-up'] ?? []);
            $recording->statements = [];
            $same = $writer->applyAtomic($b->owner, $this->source->id, $moved->sourceVersion, $changed);
            self::assertSame($moved->sourceVersion, $same->sourceVersion);
            self::assertSame([[], [], []], array_map(static fn($write): array => $write->warnings, $same->items));
            self::assertSame([],
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM publication_link'),
                ));
            $single = $writer->apply($b->owner, $this->source->id, $same->sourceVersion, $graph('one', '2026-10-30'));
            self::assertSame(['relation.time_order_changed'], $single->warnings);
            self::assertCount(2, $entries->get(null, $local->id)?->relations['follow-up'] ?? []);
        } finally {
            $connection->close();
        }
    }

    public function testTextChangesPreserveTemporalGenerationAndMovesPreserveSeries(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        $rule = $this->base->connection->fetchAssociative(
            'SELECT id,public_uuid,version,temporal_digest FROM time_rule',
        );
        self::assertIsArray($rule);
        self::assertSame(Identity::forSource($first->id, ['time_rule', 'fixed'])->bytes(), $rule['public_uuid']);
        $this->seedSelectionAndCache($first->id, (string) $rule['id']);
        $this->items->apply($this->base->owner, $this->source->id, '2', $this->event('Only text changed'));
        self::assertSame(
            $rule,
            $this->base->connection->fetchAssociative('SELECT id,public_uuid,version,temporal_digest FROM time_rule'),
        );
        self::assertSame(1, $this->rowCount('cache_evaluation_coverage'));
        self::assertSame(1, $this->rowCount('cache_occurrence'));
        $this->items->apply($this->base->owner, $this->source->id, '3', $this->event('Moved', '2026-11-02'));
        $moved = $this->base->connection->fetchAssociative('SELECT id,public_uuid,version,start_date FROM time_rule');
        self::assertIsArray($moved);
        self::assertSame($rule['id'], $moved['id']);
        self::assertSame($rule['public_uuid'], $moved['public_uuid']);
        self::assertSame('2', (string) $moved['version']);
        self::assertSame('2026-11-02', $moved['start_date']);
        self::assertSame(0, $this->rowCount('cache_evaluation_coverage'));
        self::assertSame(0, $this->rowCount('cache_occurrence'));
        self::assertSame(
            (string) $rule['id'],
            (string) $this->base->connection->fetchOne('SELECT series_id FROM personal_selection'),
        );
    }

    private function seedSelectionAndCache(Identity $publication, string $rule): void
    {
        $series = Identity::fromBytes(
            (string) $this->base->connection->fetchOne('SELECT public_uuid FROM time_rule WHERE id=?', [$rule]),
        );
        $target = SelectionTarget::occurrence($publication, $series, 'unit');
        $content = $this->base->internal($publication);
        $this->base->connection->insert('personal_selection', [
            'account_id' => $this->base->accounts->internal($this->base->admin),
            'kind' => 'agenda',
            'publication_id' => $content,
            'series_id' => $rule,
            'original_key' => 'unit',
            'target_key' => $target->digest(),
            'created_at' => '2026-10-25 12:00:00',
        ], ['target_key' => ParameterType::BINARY]);
        $generation = Identity::create()->bytes();
        $digest = hash('sha256', 'invented pre-import cache', true);
        $this->base->connection->insert('cache_evaluation_coverage', [
            'unit_kind' => 'series',
            'unit_id' => $rule,
            'generation_token' => $generation,
            'date_from' => '2026-11-01',
            'date_until' => '2026-11-02',
            'utc_from' => '2026-11-01 00:00:00',
            'utc_until' => '2026-11-02 00:00:00',
            'fingerprint' => $digest,
            'expected_row_count' => 1,
            'completed_at' => '2026-10-25 12:00:00',
        ], ['generation_token' => ParameterType::BINARY, 'fingerprint' => ParameterType::BINARY]);
        $this->base->connection->insert(
            'cache_occurrence',
            [
                'occurrence_key' => $target->digest(),
                'unit_kind' => 'series',
                'unit_id' => $rule,
                'generation_token' => $generation,
                'content_id' => $content,
                'series_id' => $rule,
                'original_key' => 'unit',
                'placement_path' => '',
                'shape' => 'date',
                'start_date' => '2026-11-01',
                'end_date' => '2026-11-02',
                'fingerprint' => $digest,
            ],
            [
                'occurrence_key' => ParameterType::BINARY,
                'generation_token' => ParameterType::BINARY,
                'fingerprint' => ParameterType::BINARY,
            ],
        );
    }

    public function testMediaCompleteGraphsKeepFinalBaselinesAndPreserveOmittedSlots(): void
    {
        $s = $this->base;
        [$media, $asset, $graphs] = $this->mediaImport();
        $use = static fn(string $slot, string $alt): ImportMediaPlacement => new ImportMediaPlacement(
            $slot,
            'en',
            $asset->id,
            $asset->version,
            $alt,
        );
        $graph = fn(array $uses): ImportGraph => new ImportGraph($this->event(), media: $uses);
        $first = $graphs->apply(
            $s->owner,
            $this->source->id,
            '1',
            $graph([$use('cover', 'First cover'), $use('gallery.1', 'Other image')]),
        );
        self::assertTrue($first->changed);
        self::assertSame($first->version, $s->version($first->id));
        self::assertSame(
            $first->version,
            (string) $s->connection->fetchOne('SELECT last_target_version FROM external_identity'),
        );
        $identity = $s->connection->fetchOne("SELECT public_uuid FROM media_use WHERE slot_key='cover'");
        $eventCount = \count($this->logs->events());
        $same = $graphs->apply(
            $s->owner,
            $this->source->id,
            $first->sourceVersion,
            $graph([$use('gallery.1', 'Other image'), $use('cover', 'First cover')]),
        );
        self::assertFalse($same->changed);
        self::assertSame([$first->version, $first->sourceVersion, $eventCount],
            [$same->version, $same->sourceVersion, \count($this->logs->events())]);
        $changed = $graphs->apply(
            $s->owner,
            $this->source->id,
            $same->sourceVersion,
            $graph([$use('cover', 'Corrected cover')]),
        );
        self::assertTrue($changed->changed);
        self::assertSame((string) $first->id, (string) $changed->id);
        self::assertSame(
            $identity,
            $s->connection->fetchOne("SELECT public_uuid FROM media_use WHERE slot_key='cover'"),
        );
        self::assertSame(2, $this->rowCount('media_use'));
        self::assertSame(
            'Corrected cover',
            $s->connection->fetchOne("SELECT alt_text FROM media_use WHERE slot_key='cover'"),
        );
        $omitted = $graphs->apply($s->owner, $this->source->id, $changed->sourceVersion, $graph([]));
        self::assertSame(2, $this->rowCount('media_use'));
        $removed = $graphs->apply(
            $s->owner,
            $this->source->id,
            $omitted->sourceVersion,
            $graph([new ImportMediaPlacement('cover', 'en')]),
        );
        self::assertSame(1, $this->rowCount('media_use'));
        self::assertSame('gallery.1', $s->connection->fetchOne('SELECT slot_key FROM media_use'));
        self::assertSame(
            $removed->version,
            (string) $s->connection->fetchOne('SELECT last_target_version FROM external_identity'),
        );
        self::assertSame($asset->version, $media->asset($s->owner, $asset->id)->version);
        $again = $graphs->apply(
            $s->owner,
            $this->source->id,
            $removed->sourceVersion,
            $graph([new ImportMediaPlacement('cover', 'en')]),
        );
        self::assertFalse($again->changed);
    }

    /** @return array{MediaApiInterface,MediaAsset,ImportGraphs} */
    private function mediaImport(): array
    {
        $s = $this->base;
        $this->mediaDirectory = sys_get_temp_dir() . '/calendify-import-media-' . bin2hex(random_bytes(12));
        $media = (new CoreServices($s->connection, $s->accounts->clock))->media(
            new LocalOriginalStorage($this->mediaDirectory),
        );
        $asset = $media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented holder'),
        );

        return [
            $media,
            $asset,
            InjectedServices::make(
                ImportGraphs::class,
                [
                    'connection' => $s->connection,
                    'clock' => $s->accounts->clock,
                    'workflow' => InjectedServices::make(
                        ImportGraphWorkflow::class,
                        [$s->connection, $s->types, $s->accounts->clock, 1000, 100000, InheritanceScope::SamePublisher],
                    ),
                ],
            ),
        ];
    }

    public function testUnchangedMediaGraphStillChecksCurrentAssetVersionAndIndependentCustody(): void
    {
        $s = $this->base;
        [$media, $asset, $graphs] = $this->mediaImport();
        $graph = fn(MediaAsset $original): ImportGraph => new ImportGraph($this->event(), media: [
            new ImportMediaPlacement('cover', 'en', $original->id, $original->version, 'Source alt'),
        ]);
        $first = $graphs->apply($s->owner, $this->source->id, '1', $graph($asset));
        $current = $media->update(
            $s->owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(
                new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented holder', 'Private revised note'),
            ),
        );
        $this->denied(fn() => $graphs->apply($s->owner, $this->source->id, $first->sourceVersion, $graph($asset)),
            'write.precondition_failed');
        self::assertSame($first->version, $s->version($first->id));
        $same = $graphs->apply($s->owner, $this->source->id, $first->sourceVersion, $graph($current));
        self::assertFalse($same->changed, 'Refreshing a concurrency guard alone is not an authored media edit.');
        self::assertSame($first->sourceVersion, $same->sourceVersion);
        $other = $s->editor('OtherOriginalOwner', ['media.manage']);
        $private = $media->upload(
            $other,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Other invented holder'),
        );
        $this->denied(fn() => $graphs->apply($s->owner, $this->source->id, $same->sourceVersion, $graph($private)),
            'resource.not_found');
        self::assertSame($first->version, $s->version($first->id));
        self::assertSame(1, $this->rowCount('media_use'));
        $media->place(
            $s->owner,
            $first->id,
            $same->version,
            new MediaUseInput($current->id, $current->version, 'cover', new MediaText('en', 'Local edit')),
        );
        $this->denied(fn() => $graphs->apply($s->owner, $this->source->id, $same->sourceVersion, $graph($current)),
            'import.local_edit_conflict');
        self::assertSame('Local edit', $s->connection->fetchOne('SELECT alt_text FROM media_use'));
    }

    public function testLateAtomicGraphFailureRollsBackMediaMappingsAndSourceCheckpoint(): void
    {
        $s = $this->base;
        [$media, $asset, $graphs] = $this->mediaImport();
        $first = new ImportGraph($this->event(), media: [
            new ImportMediaPlacement(
                'cover',
                'en',
                $asset->id,
                $asset->version,
            ),
        ]);
        $bad = new ImportGraph(
            new ImportPublication(
                'event',
                'bad-media-unit',
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'Late invalid item',
                    'late-invalid-item',
                    '{"schema":"urn:example:unknown:1","data":{}}',
                ),
            ),
        );
        try {
            $graphs->applyAtomic($s->owner, $this->source->id, '1', [$first, $bad]);
            self::fail('The later invalid definition must roll back the entire declared unit.');
        } catch (DomainException|InvalidArgumentException) {
        }
        self::assertSame(0, $this->rowCount('publication'));
        self::assertSame(0, $this->rowCount('media_use'));
        self::assertSame(0, $this->rowCount('external_identity'));
        self::assertSame('1', (string) $s->connection->fetchOne('SELECT version FROM import_source'));
        self::assertSame($asset->version, $media->asset($s->owner, $asset->id)->version);
        $complete = $graphs->applyAtomic($s->owner, $this->source->id, '1', [$first]);
        self::assertSame($s->version($complete->items[0]->id), $complete->items[0]->version);
        self::assertSame(
            $complete->items[0]->version,
            (string) $s->connection->fetchOne('SELECT last_target_version FROM external_identity'),
        );
        self::assertFalse(
            $graphs->applyAtomic($s->owner, $this->source->id, $complete->sourceVersion, [$first])->items[0]->changed,
        );
    }

    public function testAtomicMediaUnitLocksAllOriginalsBeforeItsFirstPublication(): void
    {
        $s = $this->base;
        [$media, $first] = $this->mediaImport();
        $second = $media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented holder'),
        );
        $originals = [$first, $second];
        usort($originals, static fn($left, $right): int => strcmp((string) $right->id, (string) $left->id));
        $other = new ImportPublication(
            'event',
            '13',
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Second lock item',
                'second-lock-item',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        $graphs = [];
        foreach ([$this->event(), $other] as $index => $item) {
            $asset = $originals[$index];
            $graphs[] = new ImportGraph($item, media: [
                new ImportMediaPlacement(
                    'cover',
                    'en',
                    $asset->id,
                    $asset->version,
                ),
            ]);
        }
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $writer = InjectedServices::make(
                ImportGraphs::class,
                [
                    'connection' => $connection,
                    'clock' => $s->accounts->clock,
                    'workflow' => InjectedServices::make(
                        ImportGraphWorkflow::class,
                        [$connection, $s->types, $s->accounts->clock, 1000, 100000, InheritanceScope::SamePublisher],
                    ),
                ],
            );
            $result = $writer->applyAtomic($s->owner, $this->source->id, '1', $graphs);
            self::assertCount(2, $result->items);
            $publicationLocks = array_keys(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM publication ')
                        && str_contains(
                            $sql,
                            'FOR UPDATE',
                        ),
                ),
            );
            self::assertNotEmpty($publicationLocks);
            $originalLocks = array_keys(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'FROM media_asset WHERE public_uuid=')
                        && str_contains($sql, 'FOR UPDATE'),
                ),
            );
            self::assertCount(
                2,
                array_filter($originalLocks, static fn(int $index): bool => $index < $publicationLocks[0]),
            );
            self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM media_use'));
        } finally {
            $connection->close();
        }
    }

    public function testLocalEditConflictsEvenWithAnUnchangedSourceAndNeverReturnsTheBody(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        InjectedServices::make(
            PublicationEdits::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        )->update($this->base->owner, $first->id, '1', EntryPatch::in('en')->withTitle('Locally authored title'));
        $this->denied(fn() => $this->items->apply($this->base->owner, $this->source->id, '2', $this->event()),
            'import.local_edit_conflict');
        self::assertSame('Locally authored title', $this->base->publications->get(null, $first->id)?->title);
        self::assertSame('2', $this->sources->current($this->base->owner, $this->source->id)->version);
        self::assertSame(['id', 'version', 'sourceVersion', 'changed', 'warnings'],
            array_keys(get_object_vars($first)),
        );
    }

    public function testSourceAndItemGrantsAreIndependentAndCurrent(): void
    {
        $manager = $this->base->editor('Manager', ['publisher.manage', 'event.create', 'event.manage', 'event.publish'],
        );
        $this->denied(fn() => $this->sources->current($manager, $this->source->id), 'access.denied');
        $importOnly = $this->base->editor('ImportOnly', ['content.import_file']);
        $this->denied(fn() => $this->items->apply($importOnly, $this->source->id, '1', $this->event()),
            'access.denied',
        );
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        $this->denied(fn() => $this->items->apply($importOnly, $this->source->id, '2', $this->event()),
            'access.denied',
        );
        $this->denied(fn() => $this->items->apply($this->base->owner, $this->source->id, '1', $this->event('Stale')),
            'write.precondition_failed');
        $this->base->connection->executeStatement(
            "UPDATE account SET security_version=security_version+1 WHERE username='Owner'",
        );
        $this->denied(fn() => $this->items->apply($this->base->owner, $this->source->id, '2', $this->event()),
            'authentication.no_longer_valid');
        self::assertSame('Imported event', $this->base->publications->get(null, $first->id)?->title);
    }

    public function testRetiredIdentityAndHashCollisionCannotCreateOrRepointATarget(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        $original = (string) $this->base->connection->fetchOne('SELECT source_tuple FROM external_identity');
        $tuple = json_decode($original, true, flags: \JSON_THROW_ON_ERROR);
        foreach (['different', '012', '12.0', '1.2e1'] as $differentId) {
            $tuple['data']['externalId'] = $differentId;
            $this->base->connection->executeStatement(
                'UPDATE external_identity SET source_tuple=?',
                [json_encode($tuple, \JSON_THROW_ON_ERROR)],
            );
            $this->denied(fn() => $this->items->apply($this->base->owner, $this->source->id, '2', $this->event()),
                'import.identity_collision');
        }
        // A retained retirement row is prepared directly until complete-source removal is implemented.
        $this->base->connection->executeStatement(
            'UPDATE external_identity SET source_tuple=?,publication_id=NULL,retired_at=?',
            [$original, '2026-10-25 12:00:00'],
        );
        $this->denied(fn() => $this->items->apply($this->base->owner, $this->source->id, '2', $this->event()),
            'import.retired_identity_requires_resolution');
        self::assertSame(
            $first->id->bytes(),
            $this->base->connection->fetchOne('SELECT target_uuid FROM external_identity'),
        );
        self::assertSame(1, $this->rowCount('publication'));
    }

    public function testMappingFailureRollsBackPublicationAndSourceRevisionWithoutInventingFollows(): void
    {
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_import_failure BEFORE INSERT ON external_identity FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented mapping failure'",
        );
        $calendar = new ImportPublication(
            'event_list', '8', new PublicationDraft(
                $this->base->publisher, 'calendify.calendar', 'en', 'Imported calendar', 'import-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        try {
            $this->items->apply($this->base->owner, $this->source->id, '1', $calendar);
            self::fail('Late mapping failure must abort the whole item.');
        } catch (DatabaseException) {
            self::assertSame(0, $this->rowCount('publication'));
            self::assertSame(0, $this->rowCount('personal_selection'));
            self::assertSame('1', $this->sources->current($this->base->owner, $this->source->id)->version);
            self::assertSame([], $this->logs->matching('publication.create'));
            self::assertSame([], $this->logs->matching('import.item_apply'));
        }
        $this->base->connection->executeStatement('DROP TRIGGER invented_import_failure');
        $retry = $this->items->apply($this->base->owner, $this->source->id, '1', $calendar);
        self::assertSame('2', $retry->sourceVersion);
        self::assertSame(0, $this->rowCount('personal_selection'));
    }

    public function testOpaquePayloadCannotBeReplacedAndFeedUidCannotBeRewritten(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        $this->denied(
            fn() => $this->items->apply(
                $this->base->owner,
                $this->source->id,
                '2',
                $this->event(feedUid: 'different-feed'),
            ),
            'import.feed_uid_conflict',
        );
        $opaque = '{"schema":"urn:calendify:payload:content-event:99","data":{"future":true}}';
        $this->base->connection->executeStatement(
            'UPDATE content SET attributes=? WHERE id=?',
            [$opaque, $this->base->internal($first->id)],
        );
        $stored = $this->base->connection->fetchOne('SELECT attributes FROM content');
        $this->denied(
            fn() => $this->items->apply($this->base->owner, $this->source->id, '2', $this->event('New source title')),
            'payload.wrong_selector',
        );
        self::assertSame($stored, $this->base->connection->fetchOne('SELECT attributes FROM content'));
        self::assertSame('2', $this->sources->current($this->base->owner, $this->source->id)->version);
    }

    public function testSourceCannotWriteToAnotherPublisherEvenWhenActorManagesBoth(): void
    {
        $other = InjectedServices::make(Accounts::class, [$this->base->connection, $this->base->accounts->clock])
            ->createManaged($this->base->owner, 'Another invented publisher')->id;
        $wrong = new ImportPublication(
            'event', '12', new PublicationDraft(
                $other, 'calendify.event', 'en', 'Wrong source publisher', 'wrong-publisher',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}', time: FixedTimeDefinition::date(
                    '2026-11-01',
                ),
            ),
        );
        $this->denied(fn() => $this->items->apply($this->base->owner, $this->source->id, '1', $wrong),
            'import.publisher_mismatch');
        self::assertSame(0, $this->rowCount('publication'));
        self::assertSame(0, $this->rowCount('external_identity'));
    }

    public function testShapeChangesClearObsoleteColumnsWithoutReplacingTheSeries(): void
    {
        $first = $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        $series = $this->base->connection->fetchOne('SELECT public_uuid FROM time_rule');
        $zoned = new ImportPublication(
            'event', '12', new PublicationDraft(
                $this->base->publisher,
                'calendify.event',
                'en',
                'Imported event',
                'import-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::zoned('2026-11-01T10:00:00', '2026-11-01T11:00:00', 'Europe/Berlin'),
            ), 'invented-feed-12',
        );
        $this->items->apply($this->base->owner, $this->source->id, '2', $zoned);
        self::assertNull($this->base->connection->fetchOne('SELECT start_date FROM time_rule'));
        self::assertSame(
            '2026-11-01 09:00:00.000000',
            $this->base->connection->fetchOne('SELECT start_utc FROM time_rule'),
        );
        $this->items->apply($this->base->owner, $this->source->id, '3', $this->event());
        self::assertNull($this->base->connection->fetchOne('SELECT start_utc FROM time_rule'));
        self::assertNull($this->base->connection->fetchOne('SELECT local_start FROM time_rule'));
        self::assertNull($this->base->connection->fetchOne('SELECT timezone FROM time_rule'));
        self::assertSame($series, $this->base->connection->fetchOne('SELECT public_uuid FROM time_rule'));
        self::assertSame((string) $first->id, (string) $this->base->publications->get(null, $first->id)?->id);
    }

    public function testAuthoredOverrideSurvivesTextUpdateAndBlocksAnUnresolvedMove(): void
    {
        $this->items->apply($this->base->owner, $this->source->id, '1', $this->event());
        $rule = $this->base->connection->fetchOne('SELECT id FROM time_rule');
        $this->base->connection->insert('occurrence_override', [
            'public_uuid' => Identity::create()->bytes(),
            'rule_id' => $rule,
            'original_key' => 'unit',
            'action' => 'exclude',
            'patch' => '{"schema":"urn:invented:future-override:99","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->items->apply($this->base->owner, $this->source->id, '2', $this->event('Text corrected'));
        $this->denied(
            fn() => $this->items->apply(
                $this->base->owner,
                $this->source->id,
                '3',
                $this->event('Moved', '2026-11-02'),
            ),
            'import.authored_time_requires_resolution',
        );
        self::assertSame(1, $this->rowCount('occurrence_override'));
        self::assertSame('2026-11-01', $this->base->connection->fetchOne('SELECT start_date FROM time_rule'));
        self::assertSame('3', $this->sources->current($this->base->owner, $this->source->id)->version);
    }

    public function testConcurrentDistinctActorsCannotCommitTheSameSourceRevisionTwice(): void
    {
        $other = $this->base->editor(
            'ImportRacer',
            ['content.import_file', 'event.create', 'event.manage', 'event.publish'],
        );
        $owner = $this->base->owner;
        $source = $this->source->id;
        $item = $this->event();
        $types = $this->base->types;
        $clock = $this->base->accounts->clock;
        $workers = [];
        foreach ([$owner, $other] as $actor) {
            $workers[] = static function () use ($actor, $source, $item, $types, $clock): string {
                $connection = SyntheticDatabase::connect();
                try {
                    return InjectedServices::make(ImportItems::class, [$connection, $clock, $types])->apply(
                        $actor,
                        $source,
                        '1',
                        $item,
                    )->sourceVersion;
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            };
        }
        $this->base->connection->close();
        $results = ParallelWorkers::run($workers);
        sort($results);
        self::assertSame(['2', 'write.precondition_failed'], $results);
        $connection = SyntheticDatabase::connect();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM external_identity'));
        self::assertSame('2', (string) $connection->fetchOne('SELECT version FROM import_source'));
        $connection->close();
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
        $this->sources = InjectedServices::make(
            ImportSources::class,
            [$this->base->connection, $this->base->accounts->clock],
        );
        $this->items = InjectedServices::make(
            ImportItems::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $this->source = $this->sources->register(
            $this->base->owner,
            $this->base->publisher,
            'invented-source',
            'synthetic.nodes:1',
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
        if (null !== $this->mediaDirectory && is_dir($this->mediaDirectory)) {
            foreach (new FilesystemIterator($this->mediaDirectory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($this->mediaDirectory);
        }
    }
}
