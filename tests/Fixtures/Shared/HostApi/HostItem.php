<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared\HostApi;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model\Operation;

#[ApiResource(shortName: 'CollectionOccurrencePage', operations: [
    new Get(
        uriTemplate: '/api/v1/host-items/{id}',
        name: 'host_item',
        provider: HostProvider::class,
        openapi: new Operation(summary: 'Host summary', description: 'Host description'),
    ),
    new Patch(uriTemplate: '/host-items/{id}', name: 'host_patch', read: false, processor: HostProvider::class),
])]
final readonly class HostItem
{
    public function __construct(public string $id = 'synthetic-host', public string $value = 'Host value') {}
}
