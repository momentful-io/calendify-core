<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Operations\Console\DiagnosticsCommand;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Log\OperationalRecords;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class DiagnosticsTest extends TestCase
{
    private PublicationScenario $base;
    private CoreFactory $factory;
    private CommandTester $command;
    private JsonFileLogger $logs;
    private string $logDirectory;

    public function testRetainedLogsPaginateFilterAndOmitRestrictedDataWithoutChangingFiles(): void
    {
        $b = $this->base;
        $event = $b->event('private-diagnostic', 'private');
        for ($i = 0; $i < 3; ++$i) {
            $this->logs->info('example.diagnostic', [
                'id' => (string) Identity::create(),
                'result' => 'success',
                'occurredAt' => $b->accounts->clock
                    ->now()->format('Y-m-d\TH:i:s.u\Z'),
                'actor' => (string) $b->admin->id,
                'resource' => (string) $event->id,
                'reason' => 'restricted-reason@example.invalid',
            ]);
        }
        $files = glob($this->logDirectory . '/*') ?: [];
        $before = array_map(static fn(string $file) => hash_file('sha256', $file), $files);
        $first = $this->inspect('logs', ['--limit' => '2', '--action' => 'example.diagnostic', '--result' => 'success'],
        );
        self::assertCount(2, $first['items']);
        self::assertIsString($first['next']);
        self::assertSame((string) $event->id, $first['items'][0]['resource']);
        self::assertSame((string) $b->admin->id, $first['items'][0]['actor']);
        self::assertSame(['id', 'occurredAt', 'action', 'result', 'actor', 'resource', 'correlation'],
            array_keys($first['items'][0]));
        self::assertSame($before, array_map(static fn(string $file) => hash_file('sha256', $file), $files));
        // A newer entry does not get inserted into the already-started continuation.
        $this->logs->info('example.diagnostic', [
            'id' => (string) Identity::create(),
            'result' => 'success',
            'occurredAt' => $b->accounts->clock->now()->format('Y-m-d\TH:i:s.u\Z'),
        ]);
        $beforeContinuation = array_map(static fn(string $file) => hash_file('sha256', $file), $files);
        $last = $this->inspect(
            'logs',
            ['--limit' => '2', '--action' => 'example.diagnostic', '--result' => 'success', '--after' => $first['next']],
        );
        self::assertCount(1, $last['items']);
        self::assertNull($last['next']);
        self::assertNotContains($last['items'][0]['id'], array_column($first['items'], 'id'));
        self::assertSame($beforeContinuation, array_map(static fn(string $file) => hash_file('sha256', $file), $files));
        self::assertStringNotContainsString('restricted-reason', json_encode([$first, $last], \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(
            'owner@example.invalid',
            json_encode([$first, $last], \JSON_THROW_ON_ERROR),
        );
        $b->accounts->clock->modify('+31 days');
        self::assertSame(['items' => [], 'next' => null, 'ignoredLines' => 0],
            $this->inspect('logs', ['--action' => 'example.diagnostic']));
        // A syntactically valid unmatched boundary is an empty page, not a persisted SQL cursor.
        self::assertSame([], $this->inspect('logs', ['--after' => (string) Identity::create()])['items']);
    }

    /** @param array<string,string> $options
     * @return array<string,mixed>
     */
    private function inspect(string $operation, array $options = [], int $exit = 0): array
    {
        $input = ['operation' => $operation] + $options;
        if ('health' !== $operation) {
            $input['--administrator'] = (string) $this->base->admin->id;
        }
        self::assertSame($exit, $this->command->execute($input));

        return json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testStatisticsCountPrivateAuthoredRowsAndCurrentCreationDatesWithoutIdentityData(): void
    {
        $b = $this->base;
        $b->event();
        $b->event('sensitive-title-marker', 'private');
        $b->calendar();
        $b->accounts->clock->modify('+31 days');
        $b->accounts->active('NewHuman', 'new-human@example.invalid');
        $b->calendar('recent-calendar', 'private');
        $result = $this->inspect('statistics');
        self::assertSame(4, array_sum(array_column($result['accounts'], 'total')));
        self::assertSame(
            3,
            array_sum(
                array_column(array_filter($result['accounts'], static fn(array $row): bool => 'user' === $row['kind']),
                    'total'),
            ),
        );
        self::assertSame(
            1,
            array_sum(
                array_column(
                    array_filter($result['accounts'], static fn(array $row): bool => 'managed' === $row['kind']),
                    'total',
                ),
            ),
        );
        self::assertSame(1, array_sum(array_column($result['accounts'], 'created_last_30_days')));
        self::assertSame(4, array_sum(array_column($result['publications'], 'total')));
        self::assertSame(1, array_sum(array_column($result['publications'], 'created_last_30_days')));
        self::assertSame(2, array_sum(array_column($result['dailyCreated'], 'total')));
        $wire = json_encode($result, \JSON_THROW_ON_ERROR);
        foreach (
            [
                '@example.invalid',
                'sensitive-title-marker',
                (string) $b->admin->id,
                (string) $b->publisher,
            ] as $private
        ) {
            self::assertStringNotContainsString($private, $wire);
        }
    }

    public function testHealthReportsBlockedAdmissionWhileOrdinaryDiagnosticsRemainBlocked(): void
    {
        $ready = $this->inspect('health');
        self::assertSame('ready', $ready['status']);
        self::assertGreaterThanOrEqual(0, $ready['elapsedMs']);
        self::assertGreaterThan(0, $ready['peakMemoryBytes']);
        $this->base->connection->executeStatement('UPDATE core_installation SET maintenance=1 WHERE id=1');
        $blocked = $this->inspect('health', exit: 1);
        self::assertSame('blocked', $blocked['status']);
        self::assertSame('installation.incompatible_or_maintenance', $blocked['code']);
        self::assertSame('diagnostics.refused', $this->inspect('statistics', exit: 1)['code']);
        $this->base->connection->executeStatement('UPDATE core_installation SET maintenance=0 WHERE id=1');
        self::assertSame('ready', $this->inspect('health')['status']);
    }

    public function testCurrentGlobalAuthorityPrecedesAuditCursorAndNoMalformedOptionsAreIgnored(): void
    {
        $diagnostics = $this->factory->diagnostics($this->logs);
        foreach (
            [
                fn() => $diagnostics->logs($this->base->owner, Identity::create()),
                fn() => $diagnostics->statistics($this->base->owner),
            ] as $work
        ) {
            try {
                $work();
                self::fail('A publisher owner is not a global diagnostics administrator.');
            } catch (DomainException $failure) {
                self::assertSame('access.denied', $failure->getMessage());
            }
        }
        foreach (
            [
                ['operation' => 'logs', '--limit' => '1001'],
                ['operation' => 'logs', '--action' => 'bad input'],
                ['operation' => 'health', '--limit' => '1'],
                ['operation' => 'statistics', '--result' => 'success'],
            ] as $input
        ) {
            if ('health' !== $input['operation']) {
                $input['--administrator'] = (string) $this->base->admin->id;
            }
            self::assertSame(2, $this->command->execute($input));
            self::assertSame(
                'diagnostics.invalid_input',
                json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['code'],
            );
        }
        $this->base->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE public_uuid=?',
            [$this->base->admin->id->bytes()],
            [ParameterType::BINARY],
        );
        try {
            $diagnostics->statistics($this->base->admin);
            self::fail('A stale authenticated principal must be rechecked.');
        } catch (DomainException $failure) {
            self::assertSame('authentication.no_longer_valid', $failure->getMessage());
        }
    }

    public function testExplicitOperatorLogTailIsBoundedReadOnlyAndDoesNotEmitRawContentOrPaths(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'calendify-invented-log-');
        self::assertIsString($file);
        $record = "2026-11-05T04:00:00+00:00 [error] host.diagnostic failure_class=RuntimeException private=private-log-marker\n";
        file_put_contents(
            $file,
            str_repeat('x', OperationalRecords::MAX_BYTES + 100) . "\n" . $record . 'incomplete private tail',
        );
        $before = hash_file('sha256', $file);
        try {
            $result = $this->inspect('errors', ['--file' => $file, '--limit' => '1']);
            self::assertTrue($result['tailTruncated']);
            self::assertLessThanOrEqual(OperationalRecords::MAX_BYTES, $result['inputBytes']);
            self::assertSame(RuntimeException::class, $result['items'][0]['failureClass']);
            self::assertSame('sanitized_symfony_text_tail', $result['scope']);
            self::assertStringNotContainsString('private-log-marker', $this->command->getDisplay());
            self::assertStringNotContainsString($file, $this->command->getDisplay());
            self::assertSame($before, hash_file('sha256', $file));
        } finally {
            unlink($file);
        }
        self::assertSame('diagnostics.log_unavailable', $this->inspect('errors', ['--file' => $file], 1)['code']);
        self::assertSame(
            'diagnostics.log_unavailable',
            $this->inspect('errors', ['--file' => sys_get_temp_dir()], 1)['code'],
        );
        self::assertSame(
            'diagnostics.invalid_input',
            $this->inspect('errors', ['--file' => 'php://memory'], 2)['code'],
        );
    }

    public function testErrorProjectionRechecksAuthorityBeforeParsingOperatorInput(): void
    {
        $operation = $this->factory->diagnostics($this->logs);
        try {
            $operation->errors($this->base->owner, str_repeat('x', OperationalRecords::MAX_BYTES + 1));
            self::fail('Ordinary publisher ownership cannot inspect operator log metadata.');
        } catch (DomainException $failure) {
            self::assertSame('access.denied', $failure->getMessage());
        }
        self::assertSame([],
            $operation->errors($this->base->admin, "[info] security.authentication_success\n")['items'],
        );
        self::assertSame(
            2,
            $this->command->execute(['operation' => 'errors', '--administrator' => (string) $this->base->admin->id]),
        );
        self::assertSame(
            'diagnostics.invalid_input',
            json_decode($this->command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['code'],
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->base = new PublicationScenario();
        $this->factory = new CoreFactory($this->base->connection, $this->base->accounts->clock);
        $this->logDirectory = sys_get_temp_dir() . '/calendify-diagnostics-' . bin2hex(random_bytes(8));
        $this->logs = new JsonFileLogger($this->logDirectory);
        $application = new Application();
        $application->addCommand(
            new DiagnosticsCommand(
                $this->factory->installation(),
                $this->factory->diagnostics($this->logs),
                new NullLogger(),
            ),
        );
        $this->command = new CommandTester($application->find('calendify:diagnostics'));
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
        if (isset($this->logDirectory)) {
            foreach (glob($this->logDirectory . '/*') ?: [] as $path) {
                unlink($path);
            }
            if (is_dir($this->logDirectory)) {
                rmdir($this->logDirectory);
            }
        }
    }
}
