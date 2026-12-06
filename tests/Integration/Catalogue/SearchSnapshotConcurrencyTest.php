<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/** Concurrent native search is a convenience view; source writes retain their own atomicity. */
final class SearchSnapshotConcurrencyTest extends TestCase
{
    public function testRelationChoicesSeeACurrentCommittedNativeEditWithoutIndexAdmission(): void
    {
        $s = new PublicationScenario();
        $connection = null;
        try {
            $source = $s->event('native-choice-source')->id;
            $target = $s->event('native-choice-target')->id;
            $entries = (new CoreServices($s->connection, $s->accounts->clock))->resources()->entries;
            $entries->update($s->owner, $target, $s->version($target), EntryPatch::in('en')->withTitle('Nightprobe'));
            $entered = false;
            $gate = new InstallationQueryGate(function () use ($s, $target, $entries, &$entered): void {
                $entries->update($s->owner, $target, $s->version($target), EntryPatch::in('en')->withTitle('Dayprobe'));
                $entered = true;
            });
            $connection = SyntheticDatabase::connect(queryGate: $gate);
            $reader = (new CoreServices($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('native-choice-current-', 3),
            );
            $page = $reader->relationChoices($s->owner, $source, new CatalogueQuery('Dayprobe'));
            self::assertTrue($entered);
            self::assertSame([(string) $target],
                array_map(static fn($item): string => (string) $item->id, $page->choices->items));
            self::assertSame(['Dayprobe'], array_column($page->choices->items, 'title'));
        } finally {
            $connection?->close();
            $s->connection->close();
        }
    }

    public function testIndependentNativeEditsCommitWithoutSearchPartitions(): void
    {
        $s = new PublicationScenario();
        $firstWriter = $secondWriter = null;
        try {
            $first = $s->event('native-writer-first')->id;
            $second = $s->event('native-writer-second')->id;
            self::assertSame(
                0,
                (int) $s->connection->fetchOne(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='search_index_epoch'",
                ),
            );
            $secondWriter = SyntheticDatabase::connect();
            $secondApi = (new CoreServices($secondWriter, $s->accounts->clock))->resources()->entries;
            $committed = false;
            $gate = new InstallationQueryGate(function () use ($s, $second, $secondApi, &$committed): void {
                $secondApi->update(
                    $s->owner,
                    $second,
                    $s->version($second),
                    EntryPatch::in('en')->withTitle('Second independent native edit'),
                );
                $committed = true;
            }, 'INSERT INTO publication_search_document');
            $firstWriter = SyntheticDatabase::connect(queryGate: $gate);
            $firstApi = (new CoreServices($firstWriter, $s->accounts->clock))->resources()->entries;
            $firstApi->update(
                $s->owner,
                $first,
                $s->version($first),
                EntryPatch::in('en')->withTitle('First independent native edit'),
            );
            self::assertTrue($committed, 'Only the actual publication writes may serialize their own source.');
            self::assertSame('Second independent native edit', $secondApi->get($s->owner, $second)?->title);
        } finally {
            $firstWriter?->close();
            $secondWriter?->close();
            $s->connection->close();
        }
    }

    public function testNativeIndexEditCommitsDuringSearchAndTheNextRequestUsesItsDocument(): void
    {
        $s = new PublicationScenario();
        $connection = $writer = null;
        try {
            $id = $s->event('native-concurrent-search')->id;
            $entries = (new CoreServices($s->connection, $s->accounts->clock))->resources()->entries;
            $entries->update($s->owner, $id, $s->version($id), EntryPatch::in('en')->withTitle('Nightprobe'));
            $writer = SyntheticDatabase::connect();
            $writer->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
            $writerApi = (new CoreServices($writer, $s->accounts->clock))->resources()->entries;
            $committed = false;
            $reader = new class {
                public ?Connection $connection = null;
            };
            $gate = new InstallationQueryGate(function () use ($s, $id, $writerApi, $reader, &$committed): void {
                $connection = $reader->connection;
                self::assertNotNull($connection);
                self::assertFalse($connection->isTransactionActive());
                $writerApi->update($s->owner, $id, $s->version($id), EntryPatch::in('en')->withTitle('Dayprobe'));
                $committed = true;
            }, 'SELECT * FROM (SELECT x.publication_id');
            $connection = SyntheticDatabase::connect(queryGate: $gate);
            $reader->connection = $connection;
            $reader = (new CoreServices($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('native-current-search-', 3),
            );
            $during = $reader->read(null, new CatalogueQuery(text: 'Nightprobe', kind: 'content'));
            self::assertTrue($committed, 'The ordinary search must not hold a global index lock through rendering.');
            self::assertLessThanOrEqual(1, \count($during->items));
            self::assertSame(['Dayprobe'],
                array_column($reader->read(null, new CatalogueQuery(text: 'Dayprobe', kind: 'content'))->items, 'title'),
            );
            self::assertSame([], $reader->read(null, new CatalogueQuery(text: 'Nightprobe', kind: 'content'))->items);
        } finally {
            $connection?->close();
            $writer?->close();
            $s->connection->close();
        }
    }

    public function testARevocationBeforeProtectedHydrationDoesNotExposeNewPrivateText(): void
    {
        $s = new PublicationScenario();
        $connection = null;
        try {
            $id = $s->event('native-protected-output')->id;
            $entries = (new CoreServices($s->connection, $s->accounts->clock))->resources()->entries;
            $entries->update($s->owner, $id, $s->version($id), EntryPatch::in('en')->withTitle('Nightprobe'));
            $changed = false;
            $gate = new InstallationQueryGate(function () use ($s, $id, $entries, &$changed): void {
                $entries->update(
                    $s->owner,
                    $id,
                    $s->version($id),
                    EntryPatch::in('en')->withTitle('Nightprobe private revision')->withVisibility('private'),
                );
                $changed = true;
            }, 'SELECT publication_id,locale,title');
            $connection = SyntheticDatabase::connect(queryGate: $gate);
            $reader = (new CoreServices($connection, $s->accounts->clock))->catalogueReader(
                str_repeat('native-protected-output-', 3),
            );
            $query = new CatalogueQuery(text: 'Nightprobe', kind: 'content');
            self::assertSame([], $reader->read(null, $query)->items);
            self::assertTrue($changed);
            self::assertSame([], $reader->read(null, $query)->items);
        } finally {
            $connection?->close();
            $s->connection->close();
        }
    }
}
