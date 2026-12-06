<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Module\Importing\Http\State\ImportRunProcessor;
use Calendify\Core\Module\Importing\Http\State\ImportRunProvider;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/import-sources/{source}/runs',
        uriVariables: [
            'source' => new Link(
                fromClass: self::class,
                identifiers: ['source'],
            ),
        ],
        status: 200,
        denormalizationContext: ['groups' => ['import.begin'], 'allow_extra_attributes' => false],
        input: ImportRunInput::class,
        read: false,
        name: 'calendify_import_run_begin',
        processor: ImportRunProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Get(uriTemplate: '/import-sources/{source}/runs/{id}', uriVariables: [
        'source' => new Link(
            fromClass: self::class, identifiers: ['source'],
        ),
        'id' => new Link(fromClass: self::class, identifiers: ['id']),
    ], name: 'calendify_import_run_current', provider: ImportRunProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']]),
    new Post(
        uriTemplate: '/import-sources/{source}/runs/{id}/advance',
        uriVariables: [
            'source' => new Link(
                fromClass: self::class, identifiers: ['source'],
            ),
            'id' => new Link(fromClass: self::class, identifiers: ['id']),
        ],
        status: 200,
        denormalizationContext: ['groups' => ['import.advance'], 'allow_extra_attributes' => false],
        input: ImportRunInput::class,
        read: false,
        name: 'calendify_import_run_advance',
        processor: ImportRunProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/import-sources/{source}/runs/{id}/reconciliation',
        uriVariables: [
            'source' => new Link(
                fromClass: self::class, identifiers: ['source'],
            ),
            'id' => new Link(fromClass: self::class, identifiers: ['id']),
        ],
        status: 200,
        denormalizationContext: ['groups' => ['import.preview'], 'allow_extra_attributes' => false],
        input: ImportRunInput::class,
        read: false,
        name: 'calendify_import_run_preview',
        processor: ImportRunProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/import-sources/{source}/runs/{id}/complete',
        uriVariables: [
            'source' => new Link(
                fromClass: self::class, identifiers: ['source'],
            ),
            'id' => new Link(fromClass: self::class, identifiers: ['id']),
        ],
        status: 200,
        denormalizationContext: ['groups' => ['import.complete'], 'allow_extra_attributes' => false],
        input: ImportRunInput::class,
        read: false,
        name: 'calendify_import_run_complete',
        processor: ImportRunProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class ImportRunResource
{
    /** @param list<string> $warnings */
    public function __construct(
        public string $id,
        public string $source,
        public int $nextGraph,
        public int $graphCount,
        public string $sourceVersion,
        public string $state,
        public bool $inputComplete,
        public ?string $continuation,
        #[ApiProperty(openapiContext: ['type' => 'array', 'items' => ['type' => 'string']])]
        public array $warnings,
        public ?ImportReconciliationInput $plan = null,
    ) {}

    public static function from(ImportRunView $run, string $source, ?DeletionPlan $plan = null): self
    {
        return new self(
            (string) $run->id, $source, $run->nextGraph, $run->graphCount, $run->sourceVersion,
            $run->state, $run->inputComplete, $run->continuation, $run->warnings, null === $plan
            ? null
            : new ImportReconciliationInput(
                (string) $run->id,
                self::entries($plan->targets), self::entries($plan->parents), self::entries($plan->clearMain),
            ),
        );
    }

    /** @param array<string,string> $versions
     * @return list<array{id:string,version:string}>
     */
    private static function entries(array $versions): array
    {
        $entries = [];
        foreach ($versions as $id => $version) {
            $entries[] = ['id' => $id, 'version' => $version];
        }

        return $entries;
    }
}
