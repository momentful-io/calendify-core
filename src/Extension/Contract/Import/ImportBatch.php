<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Exception\InvalidInput;

/** Parsed complete items; input completeness is not successful source reconciliation. */
final readonly class ImportBatch
{
    /** @var list<ImportGraph> */
    public array $graphs;

    /** @param array<array-key, mixed> $graphs */
    public function __construct(array $graphs, public bool $complete, public ?string $continuation)
    {
        if (!array_is_list($graphs) || \count($graphs) > 10000 || ($complete !== (null === $continuation))
            || (null !== $continuation && ('' === $continuation || \strlen($continuation) > 512))) {
            throw new InvalidInput('import.invalid_batch');
        }
        foreach ($graphs as $graph) {
            if (!$graph instanceof ImportGraph) {
                throw new InvalidInput('import.invalid_batch');
            }
        }
        $this->graphs = $graphs;
    }
}
