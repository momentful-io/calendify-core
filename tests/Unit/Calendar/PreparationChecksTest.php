<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Temporal\Value\Freshness\ReadChecks as PreparationChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreparationChecksTest extends TestCase
{
    /** @return iterable<string,array{array<mixed>}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'unknown' => [['authorization']];
        yield 'missing source prerequisite' => [['derived']];
        yield 'duplicate' => [['source', 'source']];
        yield 'object' => [['source' => true]];
        yield 'nonstring' => [[['source']]];
    }

    /** @param array<mixed> $configuration */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidOperatorConfigurationCannotBecomeAnAssuranceClaim(array $configuration): void
    {
        $this->expectExceptionMessage('freshness.invalid_checks');
        new PreparationChecks($configuration);
    }
}
