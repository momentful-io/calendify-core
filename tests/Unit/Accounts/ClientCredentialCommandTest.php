<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\ClientCredentialsInterface;
use Calendify\Core\Api\IdentityAccess\ServiceAccountsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Console\ClientCredentialCommand;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

final class ClientCredentialCommandTest extends TestCase
{
    public function testMalformedAndCrossOperationInputCannotReachTheCredentialWriter(): void
    {
        $id = '00000000-0000-4000-8000-000000001521';
        $installation = $this->createStub(InstallationInterface::class);
        $installation
            ->method('existingAdministrator')->willReturn(new AuthenticatedAccount(Identity::fromString($id), '1'));
        $credentials = $this->createMock(ClientCredentialsInterface::class);
        $credentials->expects(self::never())->method('issue');
        $credentials->expects(self::never())->method('credentials');
        $tester = new CommandTester(
            new ClientCredentialCommand(
                $installation,
                $this->createStub(ServiceAccountsInterface::class),
                $credentials,
                new NullLogger(),
            ),
        );
        $base = [
            '--administrator' => $id,
            'operation' => 'issue',
            'id' => $id,
            '--scope' => 'publisher',
            '--scope-id' => $id,
            '--actions' => '["publication.read"]',
            '--expires' => '2027-01-01T12:00:00Z',
        ];
        foreach (
            [
                ['--scope' => 'global'],
                ['--actions' => '{"action":"publication.read"}'],
                ['--actions' => '['],
                ['--expires' => '2027-02-30T12:00:00Z'],
                ['--expires' => '2027-01-01T12:00:00+01:00'],
                ['operation' => 'revoke'],
                ['operation' => 'list', '--limit' => '51'],
            ] as $change
        ) {
            self::assertSame(2, $tester->execute(array_replace($base, $change)));
            self::assertSame('{"code":"credential.invalid_input"}', trim($tester->getDisplay()));
        }
        self::assertSame(2, $tester->execute(['--administrator' => $id, 'operation' => 'list', '--limit' => '51']));
    }

    public function testUnexpectedIssuerFailureCannotPrintOrLogSecretPayload(): void
    {
        $id = '00000000-0000-4000-8000-000000001521';
        $installation = $this->createStub(InstallationInterface::class);
        $installation
            ->method('existingAdministrator')->willReturn(new AuthenticatedAccount(Identity::fromString($id), '1'));
        $credentials = $this->createMock(ClientCredentialsInterface::class);
        $credentials
            ->expects(self::once())->method('issue')->willThrowException(
                new RuntimeException('Invented private credential failure'),
            );
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())->method('warning')->with(
                'credential.administration_failed',
                ['failure_class' => RuntimeException::class],
            );
        $tester = new CommandTester(
            new ClientCredentialCommand(
                $installation,
                $this->createStub(ServiceAccountsInterface::class),
                $credentials,
                $logger,
            ),
        );
        self::assertSame(1, $tester->execute([
            '--administrator' => $id,
            'operation' => 'issue',
            'id' => $id,
            '--scope' => 'publisher',
            '--scope-id' => $id,
            '--actions' => '["publication.read"]',
            '--expires' => '2027-01-01T12:00:00Z',
        ]));
        self::assertSame('{"code":"credential.operation_refused"}', trim($tester->getDisplay()));
    }
}
