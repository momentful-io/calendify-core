<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

/** Existing import operations sharing one Core connection, catalogue and source/version protocol. */
final readonly class Imports
{
    public function __construct(
        public SourcesInterface $sources,
        public ItemsInterface $items,
        public GraphsInterface $graphs,
        public DocumentsInterface $documents,
        public InputsInterface $inputs,
        public RunsInterface $runs,
        public CompletionsInterface $completions,
        public AliasesInterface $aliases,
    ) {}
}
