<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\ContentImporter;
use Calendify\Core\Extension\Contract\Import\ImportBatch;
use Calendify\Core\Extension\Contract\Import\SourceScope;

/**
 * @internal
 */
final readonly class ImporterRegistry
{
    /** @var array<string, ContentImporter> */
    private array $parsers;

    /** @param iterable<ContentImporter> $parsers */
    public function __construct(iterable $parsers)
    {
        $installed = [];
        foreach ($parsers as $parser) {
            $key = $parser->key();
            if (!preg_match('/\A[a-z][a-z0-9_.:-]{0,95}\z/', $key) || 1 !== $parser->contractVersion()) {
                throw new OperationFailed('import.incompatible_provider');
            }
            if (isset($installed[$key])) {
                throw new OperationFailed('import.duplicate_provider');
            }
            $installed[$key] = $parser;
        }
        $this->parsers = $installed;
    }

    public function parse(BoundedDocument $document, SourceScope $scope): ImportBatch
    {
        $parser = $this->parsers[$scope->format] ?? throw new OperationFailed('import.provider_unavailable');

        return $parser->parse($document, $scope);
    }
}
