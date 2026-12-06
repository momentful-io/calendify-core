<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Real overlapping locks: current authorization stays locked without locking an absent subtype. */
final class PublicationReadRowsConcurrencyTest extends TestCase
{
    private PublicationScenario $scenario;
    private Connection $writer;

    /** @return array<string,array{string}> */
    public static function kinds(): array
    {
        return ['content' => ['content'], 'collection' => ['collection']];
    }

    #[DataProvider('kinds')]
    public function testAbsentOtherSubtypeDoesNotBlockUnrelatedUpdate(string $kind): void
    {
        // Place the selected publication between two records of the other subtype.
        $otherKind = 'content' === $kind ? 'collection' : 'content';
        $this->create($otherKind, 'before');
        $selected = $this->create($kind, 'selected');
        $unrelated = $this->create($otherKind, 'after');
        $reader = $this->scenario->connection;
        $reader->beginTransaction();
        $rows = (new PublicationReadRows($reader, true))->load([$selected]);
        self::assertSame($kind, $rows[0]['kind']);
        $field = 'content' === $otherKind ? 'event_status' : 'read_revision';
        $this->writer->transactional(fn()
            => $this->writer->executeStatement(
                'UPDATE ' . $otherKind . ' SET ' . $field . '=' . $field . ' WHERE id=?',
                [$unrelated],
            ));
        self::assertTrue($reader->isTransactionActive());
    }

    private function create(string $kind, string $slug): string
    {
        $publication = 'content' === $kind ? $this->scenario->event($slug) : $this->scenario->calendar($slug);

        return $this->scenario->internal($publication->id);
    }

    #[DataProvider('kinds')]
    public function testSelectedPublicationAndSubtypeRemainLocked(string $kind): void
    {
        $selected = $this->create($kind, 'selected');
        $reader = $this->scenario->connection;
        $reader->beginTransaction();
        self::assertCount(1, (new PublicationReadRows($reader, true))->load([$selected]));
        $field = 'content' === $kind ? 'event_status' : 'context_content_id';
        foreach (
            [
                'UPDATE publication SET access_version=access_version WHERE id=?',
                'UPDATE ' . $kind . ' SET ' . $field . '=' . $field . ' WHERE id=?',
            ] as $sql
        ) {
            try {
                $this->writer->transactional(fn() => $this->writer->executeStatement($sql, [$selected]));
                self::fail('Selected current metadata must remain guarded through consumption.');
            } catch (LockWaitTimeoutException) {
                self::assertTrue($reader->isTransactionActive());
            }
        }
        $reader->commit();
        $this->writer->transactional(fn()
            => $this->writer->executeStatement(
                'UPDATE publication SET access_version=access_version WHERE id=?',
                [$selected],
            ));
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->writer = SyntheticDatabase::connect();
        $this->writer->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
    }

    protected function tearDown(): void
    {
        foreach ([$this->writer, $this->scenario->connection] as $connection) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
        }
    }
}
