<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Operations\Console\LogCommand;
use Calendify\Core\Module\Operations\Diagnostics;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class FileLoggingTest extends TestCase
{
    public function testBootstrapAndPublisherCreationRetainVerifiedPublicActorIdentities(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $directory = sys_get_temp_dir() . '/calendify-test-actor-logs-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $logger = new JsonFileLogger($directory);
        try {
            $scenario = new PublicationScenario($logger);
            $now = $scenario->accounts->clock->now();
            $bootstrap = $logger->read($now, action: 'setup.first_administrator')['items'];
            self::assertCount(1, $bootstrap);
            self::assertSame((string) $scenario->admin->id, $bootstrap[0]['actor'] ?? null);
            $publisher = $logger->read($now, action: 'publisher.create')['items'];
            self::assertCount(1, $publisher);
            self::assertSame((string) $scenario->owner->id, $publisher[0]['actor'] ?? null);
            self::assertSame((string) $scenario->publisher, $publisher[0]['resource']);
            $assignments = $logger->read($now, action: 'roles.assign')['items'];
            self::assertCount(1, $assignments);
            self::assertSame((string) $scenario->admin->id, $assignments[0]['actor'] ?? null);
            $assignment = Identity::fromString($assignments[0]['resource']);
            InjectedServices::make(RoleAssignments::class, [$scenario->connection, $scenario->accounts->clock])->revoke(
                $scenario->admin,
                $assignment,
            );
            $revocations = $logger->read($now, action: 'roles.revoke')['items'];
            self::assertCount(1, $revocations);
            self::assertSame((string) $scenario->admin->id, $revocations[0]['actor'] ?? null);
            self::assertSame((string) $assignment, $revocations[0]['resource']);
        } finally {
            if (isset($scenario)) {
                $scenario->connection->close();
            }
            foreach (glob($directory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function testActualAccountOperationsAndPrivilegedCliInspectionWorkWithoutAnAuditTable(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $scenario = new PublicationScenario();
        $directory = sys_get_temp_dir() . '/calendify-test-sql-logs-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $logger = new JsonFileLogger($directory);
        $parameters = $scenario->connection->getParams();
        $parameters['calendify_operation_logger'] = $logger;
        $connection = DriverManager::getConnection($parameters);
        try {
            self::assertSame(
                0,
                (int) $connection->fetchOne(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audit_event'",
                ),
            );
            $accounts = new TestAccounts($connection);
            $actor = $accounts->active('FileLogUser', 'file-log-user@example.invalid');
            $diagnostics = InjectedServices::make(Diagnostics::class, [$connection, $accounts->clock, $logger]);
            $page = $diagnostics->logs($scenario->admin, action: 'authentication.login', channel: 'security');
            self::assertCount(1, $page['items']);
            self::assertSame((string) $actor->id, $page['items'][0]['actor']);
            self::assertSame('success', $page['items'][0]['result']);
            $command = new CommandTester(
                new LogCommand(InjectedServices::make(Installer::class, [$connection, $accounts->clock]), $diagnostics),
            );
            self::assertSame(
                0,
                $command->execute(
                    [
                        '--administrator' => (string) $scenario->admin->id,
                        '--action' => 'authentication.login',
                        '--channel' => 'security',
                    ],
                ),
            );
            self::assertSame($page, json_decode($command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
            $files = glob($directory . '/*.jsonl');
            self::assertIsArray($files);
            foreach ($files as $path) {
                $contents = file_get_contents($path);
                self::assertIsString($contents);
                self::assertStringNotContainsString('example.invalid', $contents);
                self::assertStringNotContainsString(TestAccounts::PASSWORD, $contents);
            }
            try {
                $diagnostics->logs($actor);
                self::fail('An ordinary account must not inspect operator logs');
            } catch (AuthorizationDenied) {
                self::assertSame(
                    1,
                    (int) $connection->fetchOne('SELECT COUNT(*) FROM account WHERE username=?', ['FileLogUser']),
                );
            }
        } finally {
            $connection->close();
            $scenario->connection->close();
            foreach (glob($directory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
