<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Publishing\Http\State\MembershipChangeProcessor;
use Calendify\Core\Module\Publishing\Http\State\MembershipProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/collections/{collection}/memberships', uriVariables: ['collection' => new Link(fromClass: CollectionResource::class, identifiers: ['id'])],
        input: MembershipInput::class,
        read: false, name: 'calendify_membership_create', processor: MembershipProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication', 'example' => 'membership_creation']],
    ),
    new Put(
        uriTemplate: '/collections/{collection}/memberships/{placement}', uriVariables: [
            'collection' => new Link(fromClass: CollectionResource::class, identifiers: ['id']),
            'placement' => new Link(fromClass: self::class, identifiers: ['id']),
        ],
        openapi: new Operation(
            summary: 'Replace placement order/offset fields',
            description: 'Use the collection aggregate ETag as If-Match. The existing child must match; placement/child identities and authored time are preserved. Complete replacement of order/offset fields, not a temporal occurrence edit. Current Core policy is rechecked.',
        ),
        input: MembershipEditInput::class, read: false, name: 'calendify_membership_replace',
        processor: MembershipChangeProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Delete(
        uriTemplate: '/collections/{collection}/memberships/{placement}',
        uriVariables: [
            'collection' => new Link(fromClass: CollectionResource::class, identifiers: ['id']),
            'placement' => new Link(fromClass: self::class, identifiers: ['id']),
        ],
        status: 200,
        openapi: new Operation(
            summary: 'Remove only this placement, preserving the child and other memberships',
            description: 'Use the collection aggregate ETag as If-Match; no request body. Core locks the current child, requires its management authority and clears the final main-collection relation atomically. No child-version query parameter is accepted. This does not delete the child, its other memberships or its canonical schedule relation. Stale HTTP preconditions fail without effects; an absent placement is a Core no-op after current parent authority.',
        ),
        input: false,
        output: self::class,
        read: false,
        deserialize: false,
        name: 'calendify_membership_remove',
        processor: MembershipChangeProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
],
    denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class MembershipResource
{
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $collectionVersion,
        public ?string $contentVersion = null,
    ) {}
}
