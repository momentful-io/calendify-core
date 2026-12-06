<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Importing;

use Calendify\Core\Api\Operations\Importing\Imports;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices;
use Calendify\Core\Tests\Fixtures\Importing\InventedImportDocument;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Doctrine\DBAL\Exception;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Generic protocol coverage with invented typed graphs, no installed document parser. */
final class ImportLifecycleTest extends TestCase
{
    private PublicationScenario $scenario;
    private Imports $imports;
    private Identity $source;

    public function testDurableProgressAndAcknowledgementRetryDoNotRepeatGraphs(): void
    {
        $s = $this->scenario;
        $document = InventedImportDocument::create($s->publisher);
        $run = Identity::create();
        $first = $this->imports->runs->begin($s->owner, $this->source, $run, '1', $document);
        self::assertSame([0, 3], [$first->nextGraph, $first->graphCount]);
        self::assertEquals($first, $this->imports->runs->begin($s->owner, $this->source, $run, '1', $document));
        $one = $this->imports->runs->advance($s->owner, $this->source, $run, 0, $document);
        self::assertSame(1, $one->nextGraph);
        self::assertEquals($one, $this->imports->runs->advance($s->owner, $this->source, $run, 0, $document));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(3, $this->imports->runs->advance($s->owner, $this->source, $run, 1, $document, 10)->nextGraph);
        $done = $this->imports->completions->complete($s->owner, $this->source, $run, $document);
        self::assertSame('complete', $done->state);
        self::assertEquals($done, $this->imports->completions->complete($s->owner, $this->source, $run, $document));
        self::assertSame(3, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testLateAtomicFailureRollsBackEarlierGraphsAndDurableProgressThenAllowsRetry(): void
    {
        $s = $this->scenario;
        $document = InventedImportDocument::create($s->publisher);
        $run = Identity::create();
        $this->imports->runs->begin($s->owner, $this->source, $run, '1', $document);
        $s->connection->executeStatement(
            "CREATE TRIGGER synthetic_import_failure BEFORE INSERT ON publication FOR EACH ROW BEGIN IF NEW.slug='import-node-1' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic_import_failure'; END IF; END",
        );
        try {
            try {
                $this->imports->runs->advance($s->owner, $this->source, $run, 0, $document, 3, atomic: true);
                self::fail('The second graph must fail.');
            } catch (Exception) {
                self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
                self::assertSame(0, $this->imports->runs->current($s->owner, $this->source, $run)->nextGraph);
            }
        } finally {
            $s->connection->executeStatement('DROP TRIGGER synthetic_import_failure');
        }
        self::assertSame(
            3,
            $this->imports->runs->advance($s->owner, $this->source, $run, 0, $document, 3, atomic: true)->nextGraph,
        );
    }

    public function testChangedBytesCannotResumeAnExistingRun(): void
    {
        $s = $this->scenario;
        $document = InventedImportDocument::create($s->publisher);
        $run = Identity::create();
        $this->imports->runs->begin($s->owner, $this->source, $run, '1', $document);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('import.manifest_changed');
        $this->imports->runs->advance(
            $s->owner,
            $this->source,
            $run,
            0,
            new BoundedDocument($document->content . "\n", batch: $document->batch),
        );
    }

    public function testIncompleteInputCannotClaimCompletedSourceReconciliation(): void
    {
        $s = $this->scenario;
        $document = InventedImportDocument::create($s->publisher, 1, false);
        $run = Identity::create();
        $this->imports->runs->begin($s->owner, $this->source, $run, '1', $document);
        $this->imports->runs->advance($s->owner, $this->source, $run, 0, $document);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('import.acquisition_incomplete');
        $this->imports->completions->complete($s->owner, $this->source, $run, $document);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $s = $this->scenario;
        $this->imports = (new ImportServices())->create($s->connection, $s->accounts->clock, [new EventType()]);
        $this->source = $this->imports->sources->register(
            $s->owner,
            $s->publisher,
            'invented-source',
            'synthetic.notes:1',
        )->id;
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
