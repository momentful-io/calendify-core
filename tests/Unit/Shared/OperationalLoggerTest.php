<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Integration\Host\OperationalLogger;
use DomainException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;

final class OperationalLoggerTest extends TestCase
{
    public function testApiDiagnosticsKeepSeverityAndFiniteSummaryWithoutPrivateContext(): void
    {
        $sink = $this->createMock(LoggerInterface::class);
        $sink
            ->expects(self::once())->method('log')->with(
                'info',
                'calendify.api.request failure_class={failure_class} method={method} status={status} correlation={correlation} elapsed_ms={elapsed_ms}',
                [
                    'failure_class' => RuntimeException::class,
                    'method' => 'POST',
                    'status' => 500,
                    'correlation' => str_repeat('a', 32),
                    'elapsed_ms' => 1.5,
                ],
            );
        (new OperationalLogger($sink))->info(
            'calendify.api.request route={route} method={method} status={status} correlation={correlation} elapsed_ms={elapsed_ms}',
            [
                'route' => '/invented/00000000-0000-4000-8000-000000008931',
                'method' => 'POST',
                'status' => 500,
                'correlation' => str_repeat('a', 32),
                'elapsed_ms' => 1.5,
                'exception' => new RuntimeException('Invented private exception'),
                'body' => 'Invented private payload',
                'account' => 'Invented account',
                'headers' => ['Authorization' => 'Invented credential'],
            ],
        );
    }

    public function testUnknownStringableIsNeverEvaluatedOrInterpolated(): void
    {
        $sink = $this->createMock(LoggerInterface::class);
        $sink->expects(self::once())->method('log')->with('warning', 'host.diagnostic', []);
        $message = new class implements Stringable {
            public function __toString(): string
            {
                throw new LogicException('Private Stringable must not be evaluated.');
            }
        };
        (new OperationalLogger($sink))->warning($message, ['message' => $message, 'token' => 'Invented credential']);
    }

    public function testMalformedSummaryAndUnloadedClassAreDroppedWithoutAutoload(): void
    {
        $sink = $this->createMock(LoggerInterface::class);
        $sink->expects(self::once())->method('log')->with('debug', 'calendify.api.request', []);
        $loads = [];
        $autoload = static function (string $class) use (&$loads): void {
            $loads[] = $class;
        };
        spl_autoload_register($autoload);
        try {
            (new OperationalLogger($sink))->debug(
                'calendify.api.request route={route} method={method} status={status} correlation={correlation} elapsed_ms={elapsed_ms}',
                [
                    'method' => ['GET'],
                    'status' => '200',
                    'correlation' => 'Invented private address',
                    'elapsed_ms' => INF,
                    'failure_class' => 'Invented\\UnloadedPrivateClass',
                ],
            );
            self::assertSame([], $loads);
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function testKnownOperationalFailureRetainsOnlyItsFixedCodeAndLoadedClass(): void
    {
        $sink = $this->createMock(LoggerInterface::class);
        $sink
            ->expects(self::once())->method('log')->with(
                'error',
                'ui.sign_in_unavailable failure_class={failure_class}',
                ['failure_class' => DomainException::class],
            );
        (new OperationalLogger($sink))->error(
            'ui.sign_in_unavailable',
            ['diagnostic' => DomainException::class, 'username' => 'Invented private username'],
        );
    }

    public function testNativeUnavailableMetadataUsesTheExistingRestrictedProjection(): void
    {
        $failure = new DomainException('evaluation.concurrent_change');
        $sink = $this->createMock(LoggerInterface::class);
        $sink
            ->expects(self::once())->method('log')->with(
                'warning',
                'native.request_unavailable failure_class={failure_class} method={method} status={status} correlation={correlation}',
                [
                    'failure_class' => $failure::class,
                    'method' => 'GET',
                    'status' => 503,
                    'correlation' => str_repeat('a', 32),
                ],
            );
        (new OperationalLogger($sink))->warning('native.request_unavailable', [
            'exception' => $failure,
            'method' => 'GET',
            'status' => 503,
            'correlation' => str_repeat('a', 32),
            'route' => '/invented-private-path',
            'query' => 'invented-private-query',
            'headers' => ['Authorization' => 'invented-private-credential'],
        ]);
    }

    public function testAnUnknownNativeEventCannotEnableRequestMetadataLogging(): void
    {
        $sink = $this->createMock(LoggerInterface::class);
        $sink->expects(self::once())->method('log')->with('warning', 'host.diagnostic', []);
        (new OperationalLogger($sink))->warning('native.request_invented-private-event', [
            'method' => 'GET',
            'status' => 503,
            'correlation' => str_repeat('a', 32),
            'body' => 'invented-private-body',
        ]);
    }
}
