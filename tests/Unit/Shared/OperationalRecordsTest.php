<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Integration\Host\OperationalLogger;
use Calendify\Core\Shared\Log\OperationalRecords;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Log\Logger;

final class OperationalRecordsTest extends TestCase
{
    public function testActualSanitizedLoggerOutputShowsOnlyBoundedNewestOperationalFailures(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        try {
            $logger = new OperationalLogger(new Logger('debug', $stream));
            $logger->warning(
                'account.administration_failed',
                ['exception' => new RuntimeException('private-exception-message'), 'email' => 'private@example.invalid'],
            );
            $logger->info(
                'calendify.api.request route={route} method={method} status={status} correlation={correlation} elapsed_ms={elapsed_ms}',
                [
                    'route' => '/private-path',
                    'method' => 'GET',
                    'status' => 503,
                    'correlation' => str_repeat('a', 32),
                    'elapsed_ms' => 2.1,
                ],
            );
            $logger->info('Authenticator successful!', ['password' => 'private-password']);
            $logger->error('private raw error text', ['exception' => new LogicException('private-stack-input')]);
            rewind($stream);
            $input = stream_get_contents($stream);
            self::assertIsString($input);
            $result = OperationalRecords::errors($input, 2);
            self::assertSame(4, $result['recognizedRecords']);
            self::assertSame(0, $result['ignoredLines']);
            self::assertTrue($result['more']);
            self::assertSame(['host.diagnostic', 'calendify.api.request'], array_column($result['items'], 'event'));
            self::assertSame(LogicException::class, $result['items'][0]['failureClass']);
            self::assertNotNull($result['items'][0]['occurredAt']);
            self::assertSame(503, $result['items'][1]['status']);
            self::assertSame(str_repeat('a', 32), $result['items'][1]['correlation']);
            $wire = json_encode($result, \JSON_THROW_ON_ERROR);
            foreach (['private', 'password', 'route', 'elapsed_ms'] as $marker) {
                self::assertStringNotContainsString($marker, $wire);
            }
        } finally {
            fclose($stream);
        }
    }

    public function testUnsupportedFormatsAndFreeTextAreCountedWithoutEchoOrClassAutoload(): void
    {
        $input = "[05-Nov-2026 04:00:00 UTC] [error] host.diagnostic failure_class=Invented\\UnloadedClass private=hidden-value\n"
            . "[error] unknown.private_event message=hidden-value\n"
            . '{"message":"[error] host.diagnostic failure_class=RuntimeException private=hidden-value"}' . "\n"
            . "free text hidden-value\n";
        $loads = [];
        $autoload = static function (string $name) use (&$loads): void {
            $loads[] = $name;
        };
        spl_autoload_register($autoload);
        try {
            $result = OperationalRecords::errors($input, 100);
            self::assertSame([], $loads);
        } finally {
            spl_autoload_unregister($autoload);
        }
        self::assertSame(1, $result['recognizedRecords']);
        self::assertSame(3, $result['ignoredLines']);
        self::assertNull($result['items'][0]['occurredAt']);
        self::assertSame('Invented\\UnloadedClass', $result['items'][0]['failureClass']);
        self::assertStringNotContainsString('hidden-value', json_encode($result, \JSON_THROW_ON_ERROR));
    }

    public function testInputAndOutputBoundsRefuseInsteadOfSilentlyDroppingAnOversizedInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('diagnostics.invalid_input');
        OperationalRecords::errors(str_repeat('x', OperationalRecords::MAX_BYTES + 1), 100);
    }

    public function testNativeReadFailureReachesTheExistingSanitizedOperatorView(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        try {
            (new OperationalLogger(new Logger('debug', $stream)))->warning('native.request_unavailable', [
                'exception' => new DomainException('evaluation.concurrent_change'),
                'status' => 503,
                'method' => 'GET',
                'correlation' => str_repeat('b', 32),
                'body' => 'invented-private-body',
            ]);
            rewind($stream);
            $input = stream_get_contents($stream);
            self::assertIsString($input);
            $record = OperationalRecords::errors($input, 10)['items'][0];
            self::assertSame('native.request_unavailable', $record['event']);
            self::assertSame(503, $record['status']);
            self::assertSame(str_repeat('b', 32), $record['correlation']);
            self::assertStringNotContainsString('invented-private-body', $input);
        } finally {
            fclose($stream);
        }
    }
}
