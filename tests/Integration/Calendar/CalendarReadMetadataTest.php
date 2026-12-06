<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Actual current SQL, no private fixtures: deferring display fields must preserve authorization/context. */
final class CalendarReadMetadataTest extends TestCase
{
    private PublicationScenario $scenario;

    /** @return iterable<string, array{bool}> */
    public static function encodings(): iterable
    {
        yield 'canonical' => [false];
        yield 'compact' => [true];
    }

    #[DataProvider('encodings')]
    public function testFullDependencyDigestIsPreservedWhileOnlyRequestedAuthorizedMetadataIsLoaded(bool $compact): void
    {
        $ids = [
            $this->scenario->calendar()->id,
            $this->scenario->event('first')->id,
            $this->scenario->event('later-one')->id,
            $this->scenario->event('later-two')->id,
        ];
        $hidden = $this->scenario->event('private', 'private')->id;
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        $connection->beginTransaction();
        try {
            $access = InjectedServices::make(PublicationAccess::class, [$connection]);
            $rows = array_map(
                static fn(Identity $id): array => $access->metadata($id)
                    ?: throw new LogicException(
                        'test.metadata_missing',
                    ),
                [...$ids, $hidden],
            );
            $visible = $access->readableBatch($rows, null);
            self::assertCount(4, $visible);
            $full = InjectedServices::make(
                CalendarReadContext::class,
                [$compact],
                InjectedServices::forConnection($connection),
            );
            $deferred = InjectedServices::make(CalendarReadContext::class, [$compact, $connection]);
            foreach ([$full, $deferred] as $context) {
                $context->bind(null, null);
                foreach ($visible as $row) {
                    $context->publication($row, true);
                }
            }
            self::assertSame($full->digest(), $deferred->digest());
            self::assertSame($full->publishers(), $deferred->publishers());
            $log->statements = [];
            $deferred->prepareMetadata([$ids[0], $ids[1], $ids[1]]);
            /** @var list<string> $statements The DBAL logger records driver callbacks during prepareMetadata. */
            $statements = $log->statements;
            self::assertCount(1, $statements);
            self::assertStringContainsString('p.id IN (?,?)', $statements[0]);
            self::assertStringContainsString('p.access_version=?', $statements[0]);
            self::assertStringNotContainsString('attributes', $statements[0]);
            self::assertStringNotContainsString('publication_text', $statements[0]);
            foreach ([$ids[0], $ids[1]] as $id) {
                self::assertEquals($full->metadata($id), $deferred->metadata($id));
                self::assertArrayNotHasKey('body', $deferred->metadata($id));
            }
            self::assertSame($full->digest(), $deferred->digest());
            $deferred->prepareMetadata([$ids[0], $ids[1]]);
            self::assertCount(1, $log->statements);
            $this->expectExceptionMessage('reader.unauthorized_hydration');
            $deferred->metadata($ids[2]);
        } finally {
            $connection->rollBack();
            $connection->close();
        }
    }

    public function testUnrecordedPrivateIdentityCannotCauseAnyMetadataQuery(): void
    {
        $public = $this->scenario->event()->id;
        $hidden = $this->scenario->event('private', 'private')->id;
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(true, $log);
        $connection->beginTransaction();
        try {
            $context = $this->context($connection, $public);
            $log->statements = [];
            try {
                $context->prepareMetadata([$public, $hidden]);
                self::fail('Unrecorded private identity must be rejected before the batch query.');
            } catch (LogicException $failure) {
                self::assertSame('reader.unauthorized_hydration', $failure->getMessage());
                self::assertSame([], $log->statements);
            }
        } finally {
            $connection->rollBack();
            $connection->close();
        }
    }

    private function context(Connection $connection, Identity $id): CalendarReadContext
    {
        $access = InjectedServices::make(PublicationAccess::class, [$connection]);
        $row = $access->metadata($id) ?: throw new LogicException('test.metadata_missing');
        self::assertTrue($access->readable($row, null));
        $context = InjectedServices::make(CalendarReadContext::class, [true, $connection]);
        $context->bind(null, null);
        $context->publication($row);

        return $context;
    }

    public function testDeferredFieldsUseAdmittedAccessRevisionWithoutACallerTransaction(): void
    {
        $id = $this->scenario->event()->id;
        $connection = $this->scenario->connection;
        $connection->beginTransaction();
        $context = $this->context($connection, $id);
        $connection->rollBack();
        $context->prepareMetadata([$id]);
        self::assertSame((string) $id, (string) Identity::fromBytes((string) $context->metadata($id)['public_uuid']));
        self::assertFalse($connection->isTransactionActive());
    }

    public function testMissingCurrentMetadataCannotBecomeAPartialSuccessfulBatch(): void
    {
        $id = $this->scenario->event()->id;
        $connection = $this->scenario->connection;
        $connection->beginTransaction();
        try {
            $context = $this->context($connection, $id);
            $internal = $this->scenario->internal($id);
            $connection->executeStatement('DELETE FROM time_rule WHERE content_id=?', [$internal]);
            $connection->delete('publication', ['id' => $internal]);
            $this->expectExceptionMessage('evaluation.context_changed');
            $context->prepareMetadata([$id]);
        } finally {
            $connection->rollBack();
        }
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}
