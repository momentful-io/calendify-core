<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Calendify\Core\Api\Publishing\Dto\DeletionPreview;
use Calendify\Core\Module\Publishing\Http\State\PublicationDeletionProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/deletions',
        status: 200,
        openapi: new OpenApiOperation(
            summary: 'Delete an explicit authored-resource plan',
            description: 'Atomically deletes the explicit target UUID/version list. Core discovers and checks current dependent references inside the transaction. No client parent versions or request receipt is required. Conditional HTTP headers are not used for this multi-root command. Core rechecks all current permissions and target versions.',
        ),
        input: PublicationDeletionInput::class,
        output: DeletionResultResource::class,
        read: false,
        name: 'calendify_publication_delete',
        processor: PublicationDeletionProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class DeletionPreviewResource
{
    /** @param list<array{id:string,version:string}> $targets
     * @param list<array{id:string,version:string}> $parents
     * @param list<array{id:string,version:string}> $clearMain
     */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public ?string $title,
        public array $targets,
        public array $parents,
        public array $clearMain,
        public ?string $titleLocale = null,
        #[ApiProperty(description: 'Authored type key, only when current read permission admits this metadata. Null for blind deletion.')] public ?string $type = null,
    ) {}

    public static function from(DeletionPreview $preview): self
    {
        return new self(
            (string) $preview->target,
            $preview->title,
            self::references($preview->plan->targets),
            self::references($preview->plan->parents),
            self::references($preview->plan->clearMain),
            $preview->titleLocale,
            $preview->type,
        );
    }

    /** @param array<string,string> $versions
     * @return list<array{id:string,version:string}>
     */
    private static function references(array $versions): array
    {
        $items = [];
        foreach ($versions as $id => $version) {
            $items[] = ['id' => $id, 'version' => $version];
        }

        return $items;
    }
}
