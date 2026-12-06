<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Importing;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\ContentImporter;
use Calendify\Core\Extension\Contract\Import\ImportBatch;
use Calendify\Core\Extension\Contract\Import\SourceScope;
use Calendify\Core\Module\Importing\ImporterRegistry;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ImporterRegistryTest extends TestCase
{
    public function testNoInstalledDocumentProviderRefusesInsteadOfGuessingASourceFormat(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('import.provider_unavailable');
        (new ImporterRegistry([]))->parse(
            new BoundedDocument('invented'),
            new SourceScope(Identity::create(), Identity::create(), 'invented', 'synthetic.notes:1'),
        );
    }

    public function testDuplicateProviderKeysAreRejectedBeforeParsing(): void
    {
        $provider = $this->provider();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('import.duplicate_provider');
        new ImporterRegistry([$provider, $provider]);
    }

    private function provider(int $version = 1): ContentImporter
    {
        return new class ($version) implements ContentImporter {
            public function __construct(private readonly int $version) {}

            public function key(): string
            {
                return 'synthetic.notes:1';
            }

            public function contractVersion(): int
            {
                return $this->version;
            }

            public function parse(BoundedDocument $document, SourceScope $scope): ImportBatch
            {
                return new ImportBatch([], true, null);
            }
        };
    }

    public function testAnIncompatibleProviderContractIsRejectedBeforeParsing(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('import.incompatible_provider');
        new ImporterRegistry([$this->provider(2)]);
    }

    public function testAnIndependentlyInstalledProviderParsesAnInventedDocumentThroughTheGenericSpi(): void
    {
        $batch = (new ImporterRegistry([$this->provider()]))->parse(
            new BoundedDocument('invented'),
            new SourceScope(Identity::create(), Identity::create(), 'invented', 'synthetic.notes:1'),
        );
        self::assertSame([], $batch->graphs);
        self::assertTrue($batch->complete);
    }
}
