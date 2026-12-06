<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Operations\Importing\Configuration\ImportLimits;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\SourceScope;
use Closure;

/** Parse/preflight once outside write locks. The callback validates machine payloads only.
 * @internal
 */
final readonly class ImportPreparation
{
    public function __construct(private ImporterRegistry $parsers, private ImportLimits $limits = new ImportLimits()) {}

    /** @param Closure(ImportGraph): void $validatePayload */
    public function prepare(BoundedDocument $document, SourceScope $scope, Closure $validatePayload): ImportPlan
    {
        $batch = $document->batch ?? $this->parsers->parse($document, $scope);
        $rows = count($batch->graphs);
        foreach ($batch->graphs as $graph) {
            $rows += count($graph->parents) + count($graph->aliases) + count($graph->media);
        }
        if ($rows > min($this->limits->maxRows, $document->limits->maxRows)) {
            throw new InvalidInput('import.document_too_many_rows');
        }
        $seen = [];
        $fingerprints = [];
        foreach ($batch->graphs as $index => $graph) {
            $validatePayload($graph);
            foreach ([$graph->item->key, ...$graph->aliases] as $key) {
                $encoded = $key->document($scope->source);
                if (isset($seen[$encoded]) && $seen[$encoded] !== $index) {
                    throw new OperationFailed('import.duplicate_manifest_key');
                }
                $seen[$encoded] = $index;
            }
            $fingerprints[] = [$graph->item->key->tuple($scope->source), bin2hex($graph->sourceHash($scope->source))];
        }
        $normalized = json_encode(
            [
                'calendify.import-plan/1',
                (string) $scope->source,
                $scope->format,
                $batch->complete,
                $batch->continuation,
                $fingerprints,
            ],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
        );

        return new ImportPlan($batch, hash('sha256', $document->content, true), hash('sha256', $normalized, true));
    }
}
