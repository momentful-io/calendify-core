<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LibraryFailureDetailsTest extends TestCase
{
    public function testPreciseLibraryDetailDoesNotChangeTheSafeTransportCode(): void
    {
        $failure = new InvalidInput(
            'The supplied display name is invalid.', detailCode: 'account.invalid_display_name',
        );
        self::assertInstanceOf(InvalidArgumentException::class, $failure);
        self::assertInstanceOf(Failure::class, $failure);
        self::assertSame('account.invalid_display_name', $failure->detailCode());
        self::assertSame('request.invalid', $failure->publicCode());
        $diagnostic = new OperationFailed('Sensitive diagnostic text', failureCode: 'operation.failed');
        self::assertSame('operation.failed', $diagnostic->detailCode());
        self::assertSame('Sensitive diagnostic text', $diagnostic->getMessage());
    }

    public function testConfiguredWindowReportsParametersWithoutEchoingSubmittedValues(): void
    {
        try {
            ViewerWindow::create(
                CivilDate::fromString('2026-01-01'),
                CivilDate::fromString('2026-01-09'),
                new DateTimeZone('UTC'),
                maxDays: 7,
            );
            self::fail('An eight-day window exceeds the configured seven days.');
        } catch (InvalidInput $failure) {
            self::assertSame(FailureKind::InvalidInput, $failure->kind());
            self::assertSame('request.invalid', $failure->publicCode());
            self::assertSame('time.invalid_window', $failure->detailCode());
            self::assertSame(['dateFrom', 'dateUntil'], $failure->fields);
            self::assertStringNotContainsString('2026', $failure->getMessage());
        }
    }
}
