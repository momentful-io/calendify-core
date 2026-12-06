<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Model\Operation;

/** Core defaults only. Host API Platform formats, prefixes and metadata remain host-owned. */
final readonly class ResourceMetadata implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $inner,
        private bool $enabled,
        private string $prefix,
    ) {}

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $metadata = $this->inner->create($resourceClass);
        if (!OwnedResources::contains($resourceClass)) {
            return $metadata;
        }
        foreach ($metadata as $index => $resource) {
            $operations = new Operations();
            if ($this->enabled) {
                foreach ($resource->getOperations() ?? [] as $name => $operation) {
                    if ($operation instanceof Patch) {
                        $operation = $operation->withInputFormats(
                            ['json' => ['application/json'], 'xml' => ['application/xml', 'text/xml']],
                        );
                    }
                    $documentation = self::openapi($operation);
                    if (null !== $documentation) {
                        $operation = $operation->withOpenapi($documentation);
                    }
                    $operations->add(
                        $name,
                        $operation
                            ->withRoutePrefix($this->prefix)
                            ->withDefaults(['_calendify_api' => true] + ($operation->getDefaults() ?? [])),
                    );
                }
            }
            $metadata[$index] = $resource->withOperations($operations);
        }

        return $metadata;
    }

    /**
     * OpenAPI model of a Core operation: marked as Core-owned and carrying the building blocks declared in
     * extraProperties['documentation'] for OpenApiFactory. Null when the operation is hidden from the document.
     */
    public static function openapi(HttpOperation $operation): ?Operation
    {
        $documentation = $operation->getOpenapi();
        if (false === $documentation) {
            return null;
        }
        $documentation = ($documentation instanceof Operation ? $documentation : new Operation())
            ->withExtensionProperty('x-calendify-core', true);
        $declaration = $operation->getExtraProperties()['documentation'] ?? null;

        return \is_array($declaration)
            ? $documentation->withExtensionProperty(OpenApiFactory::DECLARATION, $declaration)
            : $documentation;
    }
}
