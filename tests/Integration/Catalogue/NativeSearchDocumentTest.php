<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Console\FreshnessCommand;
use Calendify\Core\Module\Catalogue\Persistence\NativeSearchQueries;
use Calendify\Core\Module\Catalogue\Read\CatalogueReader;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentQueries;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

final class NativeSearchDocumentTest extends TestCase
{
    public function testInitialNativeDocumentsRollBackWithThePublicationAndCanBeCreatedAgain(): void
    {
        $s = new PublicationScenario();
        $connection = null;
        try {
            $id = Identity::create();
            $internal = null;
            $reader = new class {
                public ?Connection $connection = null;
            };
            $gate = new InstallationQueryGate(function () use ($id, $reader, &$internal): void {
                $connection = $reader->connection;
                self::assertNotNull($connection);
                $internal = $connection->fetchOne(
                    'SELECT id FROM publication WHERE public_uuid=?',
                    [$id->bytes()],
                    [ParameterType::BINARY],
                );
                throw new RuntimeException('test.native_atomic_abort');
            }, 'INSERT INTO time_rule');
            $connection = SyntheticDatabase::connect(queryGate: $gate);
            $reader->connection = $connection;
            $factory = new CoreServices($connection, $s->accounts->clock);
            $entries = $factory->resources()->entries;
            $draft = new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Atomicnativeproof',
                'native-atomic-proof',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            );
            try {
                $entries->create($s->owner, $draft, $id);
                self::fail('The injected later source failure must abort the whole creation.');
            } catch (RuntimeException $failure) {
                self::assertSame('test.native_atomic_abort', $failure->getMessage());
            }
            self::assertNotFalse($internal);
            self::assertNotNull($internal);
            self::assertSame(
                0,
                (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM publication WHERE public_uuid=?',
                    [$id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
            self::assertSame(
                0,
                (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM publication_search_document WHERE publication_id=?',
                    [$internal],
                ),
            );
            self::assertSame(
                0,
                (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM publication_search_title WHERE publication_id=?',
                    [$internal],
                ),
            );
            $entries->create($s->owner, $draft, $id);
            $page = $factory
                ->catalogueReader(str_repeat('native-atomic-proof-', 3))->read(
                    null,
                    new CatalogueQuery('Atomicnativeproof', kind: 'content'),
                );
            self::assertSame([(string) $id], array_map(static fn($item): string => (string) $item->id, $page->items));
        } finally {
            $connection?->close();
            $s->connection->close();
        }
    }

    public function testNativeCostSignalSeeksExistingKeysAcrossLargeOrdinaryIdGaps(): void
    {
        $s = new PublicationScenario();
        try {
            $core = new CoreServices($s->connection, $s->accounts->clock);
            foreach (range(0, 9) as $index) {
                $event = $s->event('native-cost-' . $index);
                $core->resources()->entries->update(
                    $s->owner,
                    $event->id,
                    '1',
                    EntryPatch::in('de')->withTitle('ErfundeneProbe'),
                );
                if (0 === $index || 9 === $index) {
                    $core->resources()->entries->update(
                        $s->owner,
                        $event->id,
                        '2',
                        EntryPatch::in('en')->withTitle('SamplerBoundary'),
                    );
                }
            }
            // Fixture-only PK spacing: every range seek hits German first; English matches remain in the same publication.
            $s->connection->executeStatement(
                "UPDATE publication_search_document SET id=publication_id*17001+CASE WHEN locale='en' THEN 1 ELSE 0 END",
            );
            $query = new CatalogueQuery('Invent', kind: 'content');
            self::assertTrue((new NativeSearchQueries($s->connection))->broad($query));
            self::assertSame(
                8,
                $core
                    ->catalogueReader(str_repeat('native-cost-gap-key-', 3))->read(null, $query)->total,
            );
            self::assertSame(
                0,
                $core
                    ->catalogueReader(str_repeat('native-cost-gap-key-', 3))->read(
                        null,
                        new CatalogueQuery('UnmatchedNativeWord'),
                    )->total,
            );
        } finally {
            $s->connection->close();
        }
    }

    public function testNativeRelevancePrecedesPresentationLanguageGroups(): void
    {
        $s = new PublicationScenario();
        try {
            $core = new CoreServices($s->connection, $s->accounts->clock);
            $entries = $core->resources()->entries;
            $english = $entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    str_repeat('Lyricprobe ', 10),
                    'native-group-english',
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-11-01'),
                ),
            );
            $entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'de',
                    'Lyricprobe',
                    'native-group-german',
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-11-01'),
                ),
            );
            $entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'Unrelated ballast',
                    'native-group-other',
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'public',
                    'published',
                    FixedTimeDefinition::date('2026-11-01'),
                ),
            );
            $reader = $core->catalogueReader(str_repeat('native-presentation-group-', 3));
            self::assertInstanceOf(CatalogueReader::class, $reader);
            $query = new CatalogueQuery('Lyricprobe', kind: 'content');
            $ordinary = $reader->read(null, $query);
            self::assertSame((string) $english->id, (string) $ordinary->items[0]->id);
            $grouped = $reader
                ->forSection('native-language-priority', discovery: [
                    'languages' => ['de', 'en'],
                    'startable' => null,
                    'upcoming' => false,
                    'excluded' => [],
                ])->read(null, $query);
            self::assertSame(array_map(static fn($item): string => (string) $item->id, $ordinary->items),
                array_map(static fn($item): string => (string) $item->id, $grouped->items));
        } finally {
            $s->connection->close();
        }
    }

    public function testAuthoredRefreshChangesOnlyEffectiveTranslationsAndPreservesInheritanceAndRollback(): void
    {
        $s = new PublicationScenario();
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $id = $s->internal($s->event('effective-document-delta')->id);
            $store = InjectedServices::make(SearchDocumentQueries::class, [$connection]);
            $texts = new PublicationQueries($connection);
            $connection->beginTransaction();
            foreach (
                [
                    'en' => ['Default', 'Fallback', 'Default body'],
                    'de' => ['Deutsch', '', 'German body'],
                    'de-AT' => ['Regional', null, null],
                    'fr' => ['French', null, ''],
                ] as $locale => $fields
            ) {
                $texts->text($id, new PublicationText($locale, ...$fields));
            }
            $store->refresh($id);
            self::assertTrue($store->verifyMany([$id])['clean']);
            $before = $connection->fetchAllAssociative(
                'SELECT * FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                [$id],
            );
            $start = \count($recording->statements);
            $store->refresh($id);
            self::assertSame([],
                array_values(
                    array_filter(
                        \array_slice($recording->statements, $start),
                        static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO publication_search_document'),
                    ),
                ));
            $texts->text($id, new PublicationText('en', 'Default', 'Changed fallback', 'Default body'));
            $store->refresh($id);
            self::assertTrue($store->verifyMany([$id])['clean']);
            $after = $connection->fetchAllAssociative(
                'SELECT * FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                [$id],
            );
            self::assertSame(array_column($before, 'id'), array_column($after, 'id'));
            self::assertSame('', $after[0]['summary']);
            self::assertSame('', $after[1]['summary']);
            self::assertSame('Changed fallback', $after[3]['summary']);
            self::assertSame('', $after[3]['body']);
            $connection->commit();
            $connection->beginTransaction();
            $connection->executeStatement(
                'DELETE FROM publication_text WHERE publication_id=? AND locale=?',
                [$id, 'de'],
            );
            $store->refresh($id);
            self::assertTrue($store->verifyMany([$id])['clean']);
            self::assertSame(
                'Default body',
                $connection->fetchOne(
                    'SELECT body FROM publication_search_document WHERE publication_id=? AND locale=?',
                    [$id, 'de-at'],
                ),
            );
            self::assertSame(
                'Changed fallback',
                $connection->fetchOne(
                    'SELECT summary FROM publication_search_document WHERE publication_id=? AND locale=?',
                    [$id, 'de-at'],
                ),
            );
            $connection->rollBack();
            self::assertSame(
                $after,
                $connection->fetchAllAssociative(
                    'SELECT * FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                    [$id],
                ),
            );
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
            $s->connection->close();
        }
    }

    public function testEveryFreshnessPaginationPairUsesTheSameNativeOnlyOrder(): void
    {
        $s = new PublicationScenario();
        try {
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            foreach (range(0, 20) as $index) {
                $title = 0 === $index % 5
                    ? 'Auralprobe' . str_repeat('x', 90) . ' lunar'
                    : str_repeat(
                        'Auralprobe ',
                        1 + $index % 4,
                    ) . 'lunar';
                $api->entries->create(
                    $s->owner,
                    new PublicationDraft(
                        $s->publisher,
                        'calendify.event',
                        'en',
                        $title,
                        'native-policy-' . $index,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        0 === $index % 7 ? 'private' : 'public',
                        'published',
                        FixedTimeDefinition::date('2026-11-01'),
                    ),
                );
            }
            $expected = array_map(static fn(string $uuid): string => (string) Identity::fromBytes($uuid),
                $s->connection->fetchFirstColumn(
                    "SELECT p.public_uuid
                FROM publication p JOIN publication_text t ON t.publication_id=p.id AND t.locale='en'
                JOIN publication_search_document d ON d.publication_id=p.id AND d.locale='en'
                WHERE p.kind='content' AND p.visibility='public' AND p.state='published' AND p.moderation_state='clear'
                    AND MATCH(d.title,d.summary,d.body) AGAINST('+Auralprobe* +lunar*' IN BOOLEAN MODE)
                ORDER BY MATCH(d.title,d.summary,d.body) AGAINST('+Auralprobe* +lunar*' IN BOOLEAN MODE) DESC,p.public_uuid ASC",
                ));
            self::assertCount(14, $expected);
            foreach (FreshnessPolicy::cases() as $freshness) {
                foreach (PaginationPolicy::cases() as $pagination) {
                    $connection = SyntheticDatabase::withReadPolicy(
                        $s->connection,
                        new ReadPolicy($freshness, $pagination),
                    );
                    try {
                        $reader = (new CoreServices($connection, $s->accounts->clock))->catalogueReader(
                            str_repeat('native-policy-key-', 3),
                        );
                        $found = [];
                        $cursor = null;
                        do {
                            $page = $reader->read(
                                null,
                                new CatalogueQuery(
                                    text: 'Auralprobe lunar',
                                    kind: 'content',
                                    pageSize: 5,
                                    cursor: $cursor,
                                ),
                            );
                            self::assertGreaterThanOrEqual(\count($page->items), $page->total);
                            self::assertLessThanOrEqual(14, $page->total);
                            if (null !== $cursor) {
                                self::assertTrue($page->totalIsLowerBound);
                            }
                            array_push(
                                $found,
                                ...
                                array_map(static fn($item): string => (string) $item->id, $page->items),
                            );
                            $cursor = $page->nextCursor;
                        } while (null !== $cursor);
                        self::assertSame($expected, $found, $freshness->value . '/' . $pagination->value);
                        $numbered = $reader->read(
                            null,
                            new CatalogueQuery(text: 'Auralprobe lunar', kind: 'content', pageSize: 5, page: 2),
                        );
                        self::assertSame(
                            \array_slice($expected, 5, 5),
                            array_map(static fn($item): string => (string) $item->id, $numbered->items),
                        );
                    } finally {
                        $connection->close();
                    }
                }
            }
        } finally {
            $s->connection->close();
        }
    }

    public function testVerifiedSearchFindsMissingAndStaleDocumentsThroughAuthoredTraversalAndRepairsAfterRollback(
    ): void {
        $s = new PublicationScenario();
        $verified = SyntheticDatabase::withReadPolicy($s->connection, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
        try {
            $id = $s->event('independent-native-doc')->id;
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            $api->entries->update(
                $s->owner,
                $id,
                $s->version($id),
                EntryPatch::in('en')->withTitle('Auralprobe lunar'),
            );
            $reader = (new CoreServices($verified, $s->accounts->clock))->catalogueReader(
                str_repeat('verified-native-key-', 3),
            );
            $query = new CatalogueQuery(text: 'Auralprobe lunar', kind: 'content');
            foreach (['missing', 'stale'] as $fault) {
                if ('missing' === $fault) {
                    $s->connection->executeStatement(
                        'DELETE FROM publication_search_document WHERE publication_id=?',
                        [$s->internal($id)],
                    );
                } else {
                    $s->connection->executeStatement(
                        "UPDATE publication_search_document SET title='Unrelated stale text' WHERE publication_id=?",
                        [$s->internal($id)],
                    );
                }
                $page = $reader->read(null, $query);
                self::assertSame([(string) $id],
                    array_map(static fn($item): string => (string) $item->id, $page->items),
                );
                self::assertSame(1, $page->total);
                self::assertFalse($verified->isTransactionActive());
                self::assertSame(
                    'Auralprobe lunar',
                    $s->connection->fetchOne(
                        'SELECT title FROM publication_search_document WHERE publication_id=?',
                        [$s->internal($id)],
                    ),
                );
            }
        } finally {
            $verified->close();
            $s->connection->close();
        }
    }

    public function testSearchContinuationAllowsNativeRankMovementEvenWithStrictTemporalPagination(): void
    {
        $s = new PublicationScenario();
        $strict = SyntheticDatabase::withReadPolicy(
            $s->connection,
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        try {
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            foreach (range(1, 3) as $index) {
                $api->entries->create(
                    $s->owner,
                    new PublicationDraft(
                        $s->publisher,
                        'calendify.event',
                        'en',
                        'Auralprobe lunar',
                        'corpus-visible-' . $index,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        'public',
                        'published',
                        FixedTimeDefinition::date('2026-11-01'),
                    ),
                );
            }
            $hidden = $api->entries->create(
                $s->owner,
                new PublicationDraft(
                    $s->publisher,
                    'calendify.event',
                    'en',
                    'Auralprobe lunar',
                    'corpus-hidden',
                    '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                    'private',
                    'published',
                    FixedTimeDefinition::date('2026-11-01'),
                ),
            );
            $reader = (new CoreServices($strict, $s->accounts->clock))->catalogueReader(
                str_repeat('strict-corpus-key-', 3),
            );
            $first = $reader->read(null, new CatalogueQuery(text: 'Auralprobe lunar', kind: 'content', pageSize: 1));
            self::assertSame(3, $first->total);
            self::assertNotNull($first->nextCursor);
            $score = fn(): string => (string) $s->connection->fetchOne(
                "SELECT MATCH(d.title,d.summary,d.body) AGAINST('+Auralprobe* +lunar*' IN BOOLEAN MODE)
                FROM publication_search_document d JOIN publication p ON p.id=d.publication_id WHERE p.visibility='public' ORDER BY d.id LIMIT 1",
            );
            $before = $score();
            // A deletion/replacement need not immediately change an engine's FULLTEXT statistics.
            // Add unrelated hidden documents so this control proves actual corpus-induced rank movement.
            foreach (range(1, 32) as $index) {
                $api->entries->create(
                    $s->owner,
                    new PublicationDraft(
                        $s->publisher,
                        'calendify.event',
                        'en',
                        'Unrelated corpus vocabulary',
                        'corpus-unrelated-' . $index,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        'private',
                        'published',
                        FixedTimeDefinition::date('2026-11-01'),
                    ),
                );
            }
            self::assertNotSame(
                $before,
                $score(),
                'The hidden write must actually move the visible native score in this engine.',
            );
            $next = $reader->read(
                null,
                new CatalogueQuery(text: 'Auralprobe lunar', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
            );
            self::assertLessThanOrEqual(1, \count($next->items));
            self::assertNotContains(
                (string) $hidden->id,
                array_map(static fn($item): string => (string) $item->id, $next->items),
            );
            self::assertTrue($next->totalIsLowerBound);
        } finally {
            $strict->close();
            $s->connection->close();
        }
    }

    public function testPortableRebuildBatchesTranslationsPreservesLargeFieldsAndRollsBack(): void
    {
        $s = new PublicationScenario();
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $id = $s->internal($s->event('portable-document-batch')->id);
            $s->connection->transactional(function () use ($s, $id): void {
                $texts = new PublicationQueries($s->connection);
                foreach (range(10, 44) as $locale) {
                    $texts->text(
                        $id,
                        new PublicationText(
                            'de-' . $locale,
                            'Regional ' . $locale,
                            0 === $locale % 2 ? '' : null,
                            'Multilingual ä ' . $locale,
                        ),
                    );
                }
            });
            $store = InjectedServices::make(SearchDocumentQueries::class, [$connection]);
            $connection->beginTransaction();
            $store->rebuild($id);
            self::assertTrue($store->verifyMany([$id])['clean']);
            self::assertSame(36, $store->verifyMany([$id])['stored']);
            $inserts = array_values(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO publication_search_document'),
                ),
            );
            self::assertCount(
                3,
                $inserts,
                'Small translations share VALUES batches, rather than requiring one insert per locale.',
            );
            self::assertStringContainsString('VALUES (?,?,?,?,?,?),(?,?,?,?,?,?)', $inserts[0]);
            $connection->commit();
            $before = $connection->fetchAllAssociative(
                'SELECT * FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                [$id],
            );
            $connection->beginTransaction();
            try {
                (new PublicationQueries($connection))->text(
                    $id,
                    new PublicationText('de-10', 'Large field', '', str_repeat('Ä', 1000000)),
                );
                $store->rebuild($id);
                self::assertTrue($store->verifyMany([$id])['clean']);
                self::assertSame(
                    2000000,
                    (int) $connection->fetchOne(
                        'SELECT OCTET_LENGTH(body) FROM publication_search_document WHERE publication_id=? AND locale=?',
                        [$id, 'de-10'],
                    ),
                );
            } finally {
                $connection->rollBack();
            }
            self::assertSame(
                $before,
                $connection->fetchAllAssociative(
                    'SELECT * FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                    [$id],
                ),
            );
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
            $s->connection->close();
        }
    }

    public function testAllTermsMatchOneEffectiveTranslationIndependentlyOfDisplayLanguage(): void
    {
        $s = new PublicationScenario();
        try {
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            $wanted = $s->event('translated-native-match')->id;
            $split = $s->event('split-native-no-match')->id;
            $inherited = $s->event('inherited-native-match')->id;
            $api->entries->update(
                $s->owner,
                $wanted,
                $s->version($wanted),
                EntryPatch::in('en')->withTitle('English display'),
            );
            $api->entries->update(
                $s->owner,
                $wanted,
                $s->version($wanted),
                EntryPatch::in('de')->withTitle('Harbour orchard'),
            );
            $api->entries->update($s->owner, $split, $s->version($split), EntryPatch::in('en')->withTitle('Orchard'));
            $api->entries->update($s->owner, $split, $s->version($split), EntryPatch::in('de')->withTitle('Harbour'));
            $api->entries->update(
                $s->owner,
                $inherited,
                $s->version($inherited),
                EntryPatch::in('en')->withTitle('Default')->withBody('Orchard'),
            );
            $api->entries->update(
                $s->owner,
                $inherited,
                $s->version($inherited),
                EntryPatch::in('fr')->withTitle('Harbour'),
            );
            $reader = (new CoreServices($s->connection, $s->accounts->clock))->catalogueReader(
                str_repeat('native-language-contract-', 3),
            );
            $page = $reader->read(null, new CatalogueQuery(text: 'Harbour orchard', kind: 'content', locale: 'en'));
            self::assertSame(2, $page->total);
            self::assertEqualsCanonicalizing([(string) $wanted, (string) $inherited],
                array_map(static fn($item): string => (string) $item->id, $page->items));
            self::assertContains('English display', array_column($page->items, 'title'));
            self::assertSame(
                0,
                $reader->read(null, new CatalogueQuery(text: 'Completelyunmatchedword', kind: 'content'))->total,
            );
        } finally {
            $s->connection->close();
        }
    }

    public function testNativePrefixCollapsesTranslationsAndSeeksByImmutableIdentity(): void
    {
        $s = new PublicationScenario();
        try {
            $s->event('native-unrelated');
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            $ids = [$s->event('many-native-translations')->id, $s->event('next-native-identity')->id];
            foreach ($ids as $id) {
                $api->entries->update($s->owner, $id, $s->version($id), EntryPatch::in('en')->withTitle('Seabrook'));
            }
            $s->connection->transactional(function () use ($s, $ids): void {
                $texts = new PublicationQueries($s->connection);
                foreach (range(1000, 1600) as $index) {
                    $texts->text($s->internal($ids[0]), new PublicationText('zz-' . $index, 'Seabrook'));
                }
                InjectedServices::make(SearchDocumentQueries::class, [$s->connection])->refresh($s->internal($ids[0]));
            });
            $reader = (new CoreServices($s->connection, $s->accounts->clock))->catalogueReader(
                str_repeat('native-stable-prefix-', 3),
            );
            $found = [];
            $cursor = null;
            do {
                $page = $reader->read(
                    null,
                    new CatalogueQuery(text: 'Seabrook', kind: 'content', pageSize: 1, cursor: $cursor),
                );
                self::assertGreaterThanOrEqual(\count($page->items), $page->total);
                self::assertLessThanOrEqual(2, $page->total);
                array_push($found, ...array_map(static fn($item): string => (string) $item->id, $page->items));
                $cursor = $page->nextCursor;
            } while (null !== $cursor);
            $expected = array_map(strval(...), $ids);
            sort($expected, \SORT_STRING);
            self::assertSame($expected, $found);
        } finally {
            $s->connection->close();
        }
    }

    public function testSparseSameScoreRangeStillFindsLaterAuthorizedContinuation(): void
    {
        $s = new PublicationScenario();
        try {
            $s->event('unrelated-native-ballast');
            $core = new CoreServices($s->connection, $s->accounts->clock);
            $entries = $core->resources()->entries;
            $identity = static fn(int $index): Identity => Identity::fromString(
                sprintf('c4c20000-0000-4000-8000-%012x', $index),
            );
            $first = $identity(1);
            $last = $identity(6000);
            foreach ([$first, $last] as $index => $id) {
                $entries->create(
                    $s->owner,
                    new PublicationDraft(
                        $s->publisher,
                        'calendify.event',
                        'en',
                        'Seabrook',
                        'sparse-public-' . $index,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        'public',
                        'published',
                        FixedTimeDefinition::date('2026-11-01'),
                    ),
                    $id,
                );
            }
            // A large interval of genuine private publications has a different, higher native
            // score. A short current-score probe cannot certify exhaustion of the continuation.
            foreach (range(2, 5001) as $index) {
                $entries->create(
                    $s->owner,
                    new PublicationDraft(
                        $s->publisher,
                        'calendify.event',
                        'en',
                        'Seabrook Seabrook Seabrook',
                        'sparse-private-' . $index,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        'private',
                        'published',
                        FixedTimeDefinition::date('2026-11-01'),
                    ),
                    $identity($index),
                );
            }
            self::assertTrue(
                (new NativeSearchQueries($s->connection))->broad(new CatalogueQuery('Seabrook', kind: 'content')),
            );
            $reader = $core->catalogueReader(str_repeat('native-sparse-score-', 3));
            $page = $reader->read(null, new CatalogueQuery('Seabrook', kind: 'content', pageSize: 1));
            self::assertSame([(string) $first],
                array_map(static fn($item): string => (string) $item->id, $page->items),
            );
            self::assertNotNull($page->nextCursor);
            $next = $reader->read(
                null,
                new CatalogueQuery('Seabrook', kind: 'content', pageSize: 1, cursor: $page->nextCursor),
            );
            self::assertSame([(string) $last], array_map(static fn($item): string => (string) $item->id, $next->items));
            self::assertNull($next->nextCursor);
            self::assertTrue($next->totalIsLowerBound);
        } finally {
            $s->connection->close();
        }
    }

    public function testOperatorCanAuditAndRecoverNativeDocumentsInBoundedBatchesBehindTheExistingBarrier(): void
    {
        $s = new PublicationScenario();
        try {
            $factory = new CoreServices($s->connection, $s->accounts->clock);
            $api = $factory->resources();
            foreach (range(1, 3) as $n) {
                $id = $s->event('recover-doc-' . $n)->id;
                $api->entries->update(
                    $s->owner,
                    $id,
                    $s->version($id),
                    EntryPatch::in('en')->withTitle('Observatory ' . $n)->withBody('Exact body'),
                );
                $api->entries->update(
                    $s->owner,
                    $id,
                    $s->version($id),
                    EntryPatch::in('de')->withTitle('Sternwarte ' . $n),
                );
            }
            $before = $s->connection->fetchAllAssociative(
                'SELECT id,version,access_version FROM publication ORDER BY id',
            );
            $maintenance = $factory->preparationMaintenance();
            // Deliberately corrupt only derived rows; authored translations remain untouched.
            $s->connection->transactional(function () use ($s): void {
                $s->connection->executeStatement("DELETE FROM publication_search_document WHERE locale='en'");
                $s->connection->executeStatement(
                    "INSERT INTO publication_search_document(publication_id,publication_uuid,locale,title,summary,body)
                    SELECT t.publication_id,p.public_uuid,t.locale,t.title,t.summary,'exact body' FROM publication_text t JOIN publication p ON p.id=t.publication_id WHERE t.locale='en'",
                );
            });
            $audit = $maintenance->searchDocuments(MaintenanceAction::Check, 500);
            self::assertFalse($audit['clean'], 'Audit compares authored bytes, including case under a CI collation.');
            try {
                $maintenance->searchDocuments(MaintenanceAction::Repair);
                self::fail('Reconstruction must require the explicit global barrier.');
            } catch (DomainException $failure) {
                self::assertSame('search.global_maintenance_required', $failure->getMessage());
            }
            $maintenance->begin();
            $s->connection->executeStatement('DELETE FROM publication_search_document');
            $reader = $factory->catalogueReader(str_repeat('recovery-search-key-', 3));
            try {
                $reader->read(null, new CatalogueQuery(text: 'Observat', kind: 'content'));
                self::fail('An incomplete recovery must not serve a successful empty search.');
            } catch (DomainException $failure) {
                self::assertSame('installation.read_freshness_maintenance', $failure->getMessage());
            }
            $command = new FreshnessCommand($maintenance, new NullLogger());
            $tester = new CommandTester($command);
            $after = null;
            $processed = 0;
            do {
                $input = ['operation' => 'search', 'value' => 'repair', '--limit' => '1'];
                if (null !== $after) {
                    $input['--after'] = $after;
                }
                self::assertSame(0, $tester->execute($input));
                $receipt = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertTrue($receipt['clean']);
                self::assertSame(1, $receipt['processed']);
                ++$processed;
                $after = $receipt['nextCursor'];
            } while ($receipt['hasMore']);
            self::assertSame(3, $processed);
            self::assertTrue($maintenance->searchDocuments(MaintenanceAction::Check, 500)['clean']);
            $maintenance->resume();
            self::assertSame(3, $reader->read(null, new CatalogueQuery(text: 'Observat', kind: 'content'))->total);
            self::assertSame(
                $before,
                $s->connection->fetchAllAssociative('SELECT id,version,access_version FROM publication ORDER BY id'),
            );
        } finally {
            $s->connection->close();
        }
    }

    public function testDocumentsResolveEachFieldAndTrackBaseAndFallbackEditsAtomically(): void
    {
        $s = new PublicationScenario();
        try {
            $id = $s->event('effective-documents')->id;
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            $api->entries->update(
                $s->owner,
                $id,
                $s->version($id),
                EntryPatch::in('en')->withTitle('Observatory')->withSummary('Fallback summary')->withBody(
                    'Fallback body',
                ),
            );
            $api->entries->update(
                $s->owner,
                $id,
                $s->version($id),
                EntryPatch::in('de')->withTitle('Sternwarte')->withSummary('')->withBody('Basis'),
            );
            $api->entries->update($s->owner, $id, $s->version($id), EntryPatch::in('de-AT')->withTitle('Regional'));
            $rows = $s->connection->fetchAllAssociative(
                'SELECT locale,title,summary,body FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                [$s->internal($id)],
            );
            self::assertSame([
                ['locale' => 'de', 'title' => 'Sternwarte', 'summary' => '', 'body' => 'Basis'],
                ['locale' => 'de-at', 'title' => 'Regional', 'summary' => '', 'body' => 'Basis'],
                [
                    'locale' => 'en',
                    'title' => 'Observatory',
                    'summary' => 'Fallback summary',
                    'body' => 'Fallback body',
                ],
            ], $rows);
            $api->entries->update($s->owner, $id, $s->version($id), EntryPatch::in('de')->withBody('Changed base'));
            self::assertSame(
                'Changed base',
                $s->connection->fetchOne(
                    'SELECT body FROM publication_search_document WHERE publication_id=? AND locale=?',
                    [$s->internal($id), 'de-at'],
                ),
            );
            $before = $s->connection->fetchAllAssociative(
                'SELECT id,title,summary,body FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                [$s->internal($id)],
            );
            $s->connection->beginTransaction();
            try {
                (new PublicationQueries($s->connection))->text(
                    $s->internal($id),
                    new PublicationText('en', 'Rolled back', null, null),
                );
                InjectedServices::make(SearchDocumentQueries::class, [$s->connection])->rebuild($s->internal($id));
            } finally {
                $s->connection->rollBack();
            }
            self::assertSame(
                $before,
                $s->connection->fetchAllAssociative(
                    'SELECT id,title,summary,body FROM publication_search_document WHERE publication_id=? ORDER BY locale',
                    [$s->internal($id)],
                ),
            );
        } finally {
            $s->connection->close();
        }
    }

    public function testNativePagesAndNumberedNavigationAgreeForUnusualSpellingsAndPrivateRows(): void
    {
        $s = new PublicationScenario();
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        $verified = SyntheticDatabase::withReadPolicy($s->connection, new ReadPolicy(FreshnessPolicy::VerifyOnRead));
        try {
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            foreach (range(0, 27) as $index) {
                $title = match ($index % 4) {
                    0 => 'Observatory alpha',
                    1 => 'Observatory alpha München',
                    2 => "Observatory's alpha",
                    default => 'Observatory' . str_repeat('x', 90) . ' alpha',
                };
                $api->entries->create(
                    $s->owner,
                    new PublicationDraft(
                        $s->publisher,
                        'calendify.event',
                        'en',
                        $title,
                        'native-search-' . $index,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        0 === $index % 7 ? 'private' : 'public',
                        'published',
                        FixedTimeDefinition::date('2026-11-01'),
                    ),
                );
            }
            $reader = (new CoreServices($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('native-search-key-', 3),
            );
            $oracle = (new CoreServices($verified, $s->accounts->clock))->catalogueReader(
                str_repeat('native-search-key-', 3),
            );
            $expected = $oracle->read(null, new CatalogueQuery(text: 'Observat alpha', kind: 'content', pageSize: 100));
            $numbered = $reader->read(
                null,
                new CatalogueQuery(text: 'Observat alpha', kind: 'content', pageSize: 5, page: 4),
            );
            self::assertSame(
                array_map(static fn($item): string => (string) $item->id, \array_slice($expected->items, 15, 5)),
                array_map(static fn($item): string => (string) $item->id, $numbered->items),
            );
            self::assertSame($expected->total, $numbered->total);
            $found = [];
            $cursor = null;
            do {
                $page = $reader->read(
                    null,
                    new CatalogueQuery(text: 'Observat alpha', kind: 'content', pageSize: 5, cursor: $cursor),
                );
                self::assertGreaterThanOrEqual(\count($page->items), $page->total);
                self::assertLessThanOrEqual($expected->total, $page->total);
                foreach ($page->items as $item) {
                    self::assertArrayNotHasKey((string) $item->id, $found);
                    $found[(string) $item->id] = true;
                }
                $cursor = $page->nextCursor;
            } while (null !== $cursor);
            self::assertEqualsCanonicalizing(
                array_map(static fn($item): string => (string) $item->id, $expected->items),
                array_keys($found),
            );
            self::assertStringContainsString('FROM publication_search_document', implode(' ', $recording->statements));
        } finally {
            $connection->close();
            $verified->close();
            $s->connection->close();
        }
    }
}
