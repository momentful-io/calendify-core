<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Publishing\Http\State\EditorialPageProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/editorial/publishers',
        name: 'calendify_editorial_publishers',
        provider: EditorialPageProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['editorial_paging'], 'append' => 'publishing.editorial.privateRead']],
        openapi: new Operation(
            description: 'Current interactive authoring publishers with admitted names, revisions and creatable type descriptors. Blind editors receive null private fields. UUID keyset paging: after and limit (1..100, default 30). canCreatePublisher is advisory; the create command rechecks current authority.',
        ),
    ),
    new Get(
        uriTemplate: '/editorial/publishers/{id}/publications',
        name: 'calendify_editorial_publications',
        provider: EditorialPageProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['editorial_paging', 'editorial_locale', 'editorial_type'], 'append' => 'publishing.editorial.privateRead']],
        openapi: new Operation(
            description: 'Current publisher-scoped authoring list, including authorized blind management references with null private fields. after and limit (1..100, default 30), locale (default en), optional installed type. Type filters include only independently readable rows before paging; unfiltered lists retain authorized blind references.',
        ),
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class EditorialPageResource
{
    /** @param list<PublisherEditingResource|PublicationEditingResource> $items */
    public function __construct(public array $items, public ?string $nextAfter, public bool $canCreatePublisher) {}
}
