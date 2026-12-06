<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Privacy;

use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\ErasureAdministrationInterface;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\Console\ErasureCheckCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ErasureCheckCommandTest extends TestCase
{
    public function testCommittedErasureWithFailedExternalLogRemainsVisibleAndReturnsFailureWithoutReplay(): void
    {
        $actor = new AuthenticatedAccount(Identity::create(), '1');
        $account = Identity::create();
        $installation = $this->createStub(InstallationInterface::class);
        $installation->method('existingAdministrator')->willReturn($actor);
        $erasure = $this->createMock(ErasureAdministrationInterface::class);
        $erasure
            ->expects(self::once())->method('erase')->with($actor, $account)->willReturn(
                new AccountErasureResult(false, false),
            );
        $erasure->expects(self::never())->method('check');
        $command = new CommandTester(new ErasureCheckCommand($installation, $erasure));
        self::assertSame(
            1,
            $command->execute(
                ['--administrator' => (string) $actor->id, '--account' => (string) $account, '--erase' => true],
            ),
        );
        self::assertSame(['erased' => (string) $account, 'cleanupPending' => false, 'logRecorded' => false],
            json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }
}
