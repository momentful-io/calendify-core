<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\Importing\Configuration\ImportLimits;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\ImportBatch;
use Calendify\Core\Shared\Json\StrictJson;
use SensitiveParameter;
use stdClass;

/** Exact source bytes and the same normalized graph grammar as bulk, within validated document input limits. */
final readonly class ImportDocumentDecoder
{
    public function __construct(private ImportGraphDecoder $graphs) {}

    public function decode(#[SensitiveParameter] string $document): BoundedDocument
    {
        $limits = new ImportLimits();
        $original = (new StrictJson(16777216))->decode($document);
        $this->requireEnvelope($original);
        $continuation = $original->continuation ?? null;
        if (null !== $continuation && !\is_string($continuation)) {
            throw new InvalidInput('request.invalid');
        }
        $decoded = json_decode($document, true, 64, \JSON_THROW_ON_ERROR);
        $graphs = [];
        foreach ($original->graphs as $index => $graph) {
            $graphs[] = $this->graphs->decode($decoded['graphs'][$index], $graph, 'json');
        }

        return new BoundedDocument(
            $document,
            16777216,
            new ImportBatch($graphs, $original->complete, $continuation),
            $limits,
        );
    }

    /** @phpstan-assert object{schema:string,complete:bool,graphs:list<mixed>,continuation?:mixed} $original */
    private function requireEnvelope(mixed $original): void
    {
        if (!$original instanceof stdClass
            || [] !== array_diff(
                array_keys(get_object_vars($original)),
                ['schema', 'graphs', 'complete', 'continuation'],
            )
            || ($original->schema ?? null) !== 'calendify.native-graph-document:1'
            || !\is_bool($original->complete ?? null)
            || !\is_array($original->graphs ?? null)
            || !array_is_list($original->graphs)
            || \count($original->graphs) > 10000) {
            throw new InvalidInput('request.invalid');
        }
    }
}
