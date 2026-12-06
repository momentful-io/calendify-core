<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Time;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Module\Calendar\Fixed\PreparedFixedScope;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedRuleQuery;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FixedReadSnapshotTest extends TestCase
{
    /** @return iterable<string,array{bool}> */
    public static function changes(): iterable
    {
        yield 'display_only' => [false];
        yield 'time_changed' => [true];
    }

    #[DataProvider('changes')]
    public function testFixedCandidatesRecheckTimeWhileHydratingCurrentDisplay(bool $timeChanged): void
    {
        $s = new PublicationScenario();
        $reader = SyntheticDatabase::connect();
        try {
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            $entry = $s->event()->id;
            $capturedVersion = $s->version($entry);
            $window = ViewerWindow::create(
                CivilDate::fromString('2026-11-01'),
                CivilDate::fromString('2026-12-01'),
                new DateTimeZone('UTC'),
            )->evaluation;
            ReaderConnection::prepareCurrentRead($reader);
            $reader->beginTransaction();
            $scope = PreparedFixedScope::forContents(
                connection: $reader,
                contents: [$s->internal($entry)],
                account: null,
                policy: InjectedServices::make(PublicationReadScope::class, [$reader, null]),
                publicationAccess: InjectedServices::service(
                    $reader,
                    PublicationAccess::class,
                    'calendify.core.module.publishing.publicationaccess',
                ),
                fixedReadQueries: InjectedServices::service(
                    $reader,
                    FixedReadQueries::class,
                    'calendify.core.module.calendar.persistence.fixed.fixedreadqueries',
                ),
                publicationReadRowsForCompact: InjectedServices::service(
                    $reader,
                    PublicationReadRows::class,
                    'calendify.core.module.publishing.persistence.publicationreadrows.compact.true',
                ),
            );
            [$sql, $parameters, $types] = (new FixedRuleQuery($scope->query()))->batch($window, false, null, null);
            $captured = $reader->fetchAllAssociative($sql, $parameters, $types);
            self::assertCount(1, $captured);
            $patch = $timeChanged ? EntryPatch::in('en')->withFixedTime(FixedTimeDefinition::date('2026-11-09'))
                : EntryPatch::in('en')->withTitle('Current fixed display');
            $updated = $api->entries->update($s->owner, $entry, $s->version($entry), $patch);
            self::assertNotSame($capturedVersion, $updated->version);
            if ($timeChanged) {
                $this->expectException(DomainException::class);
                $this->expectExceptionMessage('evaluation.context_changed');
            }
            self::assertCount(1, $scope->readable($captured));
            self::assertSame(
                'Current fixed display',
                $reader->fetchOne(
                    'SELECT title FROM publication_text WHERE publication_id=? AND locale=?',
                    [$s->internal($entry), 'en'],
                ),
            );
        } finally {
            if ($reader->isTransactionActive()) {
                $reader->rollBack();
            }
            $reader->close();
            $s->connection->close();
        }
    }
}
