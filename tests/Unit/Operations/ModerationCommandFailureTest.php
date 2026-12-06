<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Operations;

use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Operations\ModerationInspectionInterface;
use Calendify\Core\Api\Operations\ModerationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Operations\Console\ModerationCommand;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

final class ModerationCommandFailureTest extends TestCase
{
    public function testUnexpectedFailureExcludesPrivateExceptionAndReasonFromConsoleAndLogs(): void
    {
        $installation = $this->createMock(InstallationInterface::class);
        $installation
            ->expects(self::once())->method('existingAdministrator')->willThrowException(
                new RuntimeException('invented private endpoint'),
            );
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())->method('warning')->with(
                'moderation.command_failed',
                ['failure_class' => RuntimeException::class],
            );
        $command = new CommandTester(
            new ModerationCommand(
                $installation,
                $this->createStub(ModerationInterface::class),
                $this->createStub(ModerationInspectionInterface::class),
                $logger,
            ),
        );
        self::assertSame(1, $command->execute([
            'operation' => 'hold',
            'id' => (string) Identity::create(),
            '--administrator' => (string) Identity::create(),
            '--expected-version' => '1',
            '--reason' => 'Invented restricted reason',
        ]));
        self::assertSame('{"code":"moderation.operation_refused"}', trim($command->getDisplay()));
    }
}
