<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Shared\Http\ResourceMetadata;
use LogicException;
use ReflectionClass;

/** The OpenAPI model that ResourceMetadata hands to OpenApiFactory for a real Core resource operation. */
final class CoreOpenApi
{
    /** @param class-string $resourceClass */
    public static function operation(string $resourceClass, string $uriTemplate, string $method): Operation
    {
        foreach ((new ReflectionClass($resourceClass))->getAttributes(ApiResource::class) as $attribute) {
            foreach ($attribute->newInstance()->getOperations() ?? [] as $operation) {
                if ($uriTemplate === $operation->getUriTemplate()
                    && $method === $operation->getMethod()) {
                    return ResourceMetadata::openapi($operation)
                        ?? throw new LogicException('Hidden operation ' . $method . ' ' . $uriTemplate . '.');
                }
            }
        }

        throw new LogicException('No ' . $method . ' ' . $uriTemplate . ' on ' . $resourceClass . '.');
    }
}
