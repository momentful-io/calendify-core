<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Personal;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\PersonalUse\PersonalStreamReaderInterface;
use Calendify\Core\Tests\Fixtures\Personal\PersonalStreamKernel;
use Doctrine\DBAL\Connection;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('local-integration')]
final class PersonalStreamCompositionTest extends TestCase
{
    private string $root;
    private ?PersonalStreamKernel $kernel = null;

    public function testPersonalReaderWorksWithoutCalendarReaderOrAccountAuthenticationServices(): void
    {
        $this->kernel = new PersonalStreamKernel($this->root, true, str_repeat('synthetic-personal-cursor-', 3));
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $reader = $container->get('synthetic.personal');
        self::assertInstanceOf(PersonalStreamReaderInterface::class, $reader);
        $api = $container->get('synthetic.api');
        self::assertInstanceOf(CalendifyApi::class, $api);
        self::assertSame($reader, $api->personalStream);
        self::assertNull($api->occurrences);
        self::assertNull($api->authentication->apiSessions);
        $connection = $container->get('synthetic.connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertFalse($connection->isConnected());
    }

    public function testDisabledCapabilityKeepsTheFacadeNullableAndDoesNotRequireAKey(): void
    {
        $this->kernel = new PersonalStreamKernel($this->root, false, '');
        $this->kernel->boot();
        $api = $this->kernel->getContainer()->get('synthetic.api');
        self::assertInstanceOf(CalendifyApi::class, $api);
        self::assertNull($api->personalStream);
        self::assertNull($api->occurrences);
    }

    public function testEnablingWithoutATrustedCursorKeyRefusesComposition(): void
    {
        $this->kernel = new PersonalStreamKernel($this->root, true, '');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('configuration.personal_cursor_key_required');
        $this->kernel->boot();
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/calendify-personal-composition-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/project', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        foreach (
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            ) as $path
        ) {
            if ($path->isDir() && !$path->isLink()) {
                rmdir($path->getPathname());
            } else {
                unlink($path->getPathname());
            }
        }
        rmdir($this->root);
    }
}
