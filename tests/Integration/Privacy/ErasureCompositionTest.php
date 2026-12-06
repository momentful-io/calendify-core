<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\LibraryKernel;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Filesystem\Filesystem;

/** Real bundle/lazy facade construction and SQL/file effects, using isolated invented data. */
final class ErasureCompositionTest extends TestCase
{
    /** @return iterable<string,array{bool}> */
    public static function mediaModes(): iterable
    {
        yield 'accounts without media' => [false];
        yield 'accounts with original cleanup' => [true];
    }

    #[DataProvider('mediaModes')]
    public function testConfiguredCleanupLimitReachesTheActualErasureThroughTheSymfonyFacade(bool $media): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $scenario = new PublicationScenario();
        $root = sys_get_temp_dir() . '/calendify-test-erasure-composition-' . bin2hex(random_bytes(8));
        mkdir($root . '/project', 0700, true);
        $kernel = new LibraryKernel(
            $root, databaseUrl: 'mysql://root@127.0.0.1:3306/calendify_test_' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
            configuration: [
                'accounts' => [
                    'enabled' => true,
                    'security_directory' => $root . '/security',
                    'limiter_key' => str_repeat('synthetic-erasure-limit-key', 3),
                    'dummy_hash' => 'synthetic-unrequested-hash',
                ],
                'media' => ['enabled' => $media, 'original_directory' => $media ? $root . '/originals' : ''],
                'erasure' => ['enabled' => true, 'directory' => $root . '/erasure-log', 'cleanup_limit' => 7],
                'operation_log' => ['directory' => $root . '/operation-log'],
            ],
        );
        try {
            $kernel->boot();
            $api = $kernel->getContainer()->get('synthetic.api');
            self::assertInstanceOf(CalendifyApi::class, $api);
            self::assertNotNull($api->authentication->accountErasure);
            if ($media) {
                self::assertNotNull($api->media);
                $asset = $api->media->upload(
                    $scenario->owner,
                    Identity::create(),
                    SyntheticImages::png(),
                    new RightsDeclaration(),
                );
                self::assertSame('ready', $asset->state);
                self::assertDirectoryExists($root . '/originals');
            }
            $result = $api->authentication->accountErasure->confirm(
                $scenario->owner,
                TestAccounts::PASSWORD,
                $scenario->accounts->address,
            );
            self::assertFalse($result->cleanupPending);
            self::assertTrue($result->logRecorded);
            self::assertFalse($scenario->connection->isTransactionActive());
            self::assertFalse(
                $scenario->connection->fetchOne(
                    'SELECT id FROM account WHERE public_uuid=?',
                    [$scenario->owner->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
            self::assertSame(0, (int) $scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
            self::assertSame(0, (int) $scenario->connection->fetchOne('SELECT COUNT(*) FROM media_asset'));
            self::assertArrayHasKey(
                (string) $scenario->owner->id,
                (new ErasureLog($root . '/erasure-log'))->accounts(new DateTimeImmutable('now')),
            );
            if ($media) {
                $files = iterator_to_array(
                    new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($root . '/originals', FilesystemIterator::SKIP_DOTS),
                    ),
                );
                self::assertSame([], $files);
            }
        } finally {
            $kernel->shutdown();
            $scenario->connection->close();
            (new Filesystem())->remove($root);
        }
    }
}
