<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Operations;

use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Operations\Console\SetupCommand;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

final class SetupCommandFailureTest extends TestCase
{
    public function testOperationalFailurePrintsAndLogsNoRawException(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects(self::once())->method('getDatabasePlatform')->willThrowException(
                new RuntimeException('invented private endpoint secret'),
            );
        $clock = new MockClock('2026-10-25T12:00:00Z');
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())->method('error')->with(
                'setup.unavailable',
                ['failure_class' => RuntimeException::class],
            );
        $command = new CommandTester(
            new SetupCommand(InjectedServices::make(Installer::class, [$connection, $clock]),
                InjectedServices::make(RoleAssignments::class, [$connection, $clock]),
                $logger),
        );
        self::assertSame(1, $command->execute(['operation' => 'install']));
        self::assertSame('{"code":"setup.unavailable"}', trim($command->getDisplay()));
    }
}
