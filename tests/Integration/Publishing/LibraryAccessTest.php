<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Host\AuditCorrelationInterface;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\LibraryKernel;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LibraryAccessTest extends TestCase
{
    public function testActualCatalogueAndDiscoveryUseTheSameConfiguredOperationsThroughBothAccessStyles(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $scenario = new PublicationScenario();
        $event = $scenario->event();
        $scenario->event('hidden-entry', 'private');
        $calendar = $scenario->calendar();
        $root = sys_get_temp_dir() . '/calendify-test-library-sql-' . bin2hex(random_bytes(8));
        $kernel = new LibraryKernel(
            $root,
            true,
            'mysql://root@127.0.0.1:3306/calendify_test_' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
        );
        try {
            $kernel->boot();
            $api = $kernel->getContainer()->get('synthetic.api');
            self::assertInstanceOf(CalendifyApi::class, $api);
            $correlationPort = $kernel->getContainer()->get('synthetic.correlation');
            self::assertInstanceOf(AuditCorrelationInterface::class, $correlationPort);
            $correlation = str_repeat('c', 32);
            $correlationPort->setAuditCorrelation($correlation);
            self::assertSame($correlation, $correlationPort->auditCorrelation());
            self::assertSame(
                '2',
                $api->entries->update(
                    $scenario->owner,
                    $event->id,
                    '1',
                    EntryPatch::in('en')->withTitle('Correlated synthetic update'),
                )->version,
            );
            $events = (new JsonFileLogger($root . '/logs/calendify'))->read(
                new DateTimeImmutable('now'),
                action: 'publication.update',
                result: 'success',
            )['items'];
            self::assertCount(1, $events);
            self::assertSame($correlation, $events[0]['correlation']);
            self::assertSame((string) $event->id, $events[0]['resource']);
            $query = new CatalogueQuery(kind: 'content', sort: 'newest');
            self::assertNotNull($api->catalogue);
            self::assertNotNull($api->discovery);
            $page = $api->catalogue->read(null, $query);
            $catalogue = $kernel->getContainer()->get('synthetic.catalogue');
            self::assertInstanceOf(CatalogueReaderInterface::class, $catalogue);
            $direct = $catalogue->read(null, $query);
            self::assertSame([(string) $event->id],
                array_map(static fn($item): string => (string) $item->id, $page->items));
            self::assertEquals($direct, $page);
            $sections = $api->discovery->sections();
            self::assertNotEmpty($sections);
            $discovery = $api->discovery->read(null, 'new', pageSize: 2);
            self::assertContains(
                (string) $calendar->id,
                array_map(static fn($item): string => (string) $item->id, $discovery->items),
            );
        } finally {
            $kernel->shutdown();
            $scenario->connection->close();
            (new Filesystem())->remove($root);
        }
    }
}
