<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Module\Accounts\Http\Resource\AccountProfileResource;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Module\Media\Http\Resource\MediaRemoveUseInput;
use Calendify\Core\Module\Media\Http\Resource\MediaUseInput;
use Calendify\Core\Module\Media\Http\Resource\MediaViewsResource;
use Calendify\Core\Module\Media\Http\State\MediaContextProvider;
use Calendify\Core\Module\Publishing\Http\State\AuthoredListProvider;
use Calendify\Core\Module\Publishing\Http\State\AuthoredPatchProcessor;
use Calendify\Core\Module\Publishing\Http\State\CategoryProvider;
use Calendify\Core\Module\Publishing\Http\State\CreatePublicationProcessor;
use Calendify\Core\Module\Publishing\Http\State\LocationProvider;
use Calendify\Core\Module\Publishing\Http\State\MembershipPageProvider;
use Calendify\Core\Module\Publishing\Http\State\PublicationDeletionProcessor;
use Calendify\Core\Module\Publishing\Http\State\PublicationProvider;
use Calendify\Core\Module\Publishing\Http\State\RoomProcessor;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;

#[ApiResource(shortName: 'Collection', operations: [
    new Get(
        uriTemplate: '/collections/{id}', openapi: new Operation(
            summary: 'Read one calendar/schedule/programme',
            description: 'Ordinary current read rights apply. A UUID belonging to another resource family returns the same opaque404 as an inaccessible or absent object. Only the optional locale query parameter is supported.',
        ), name: 'calendify_collection_read',
        provider: PublicationProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
    ),
    new Get(
        uriTemplate: '/collections',
        openapi: new Operation(
        ),
        output: CataloguePageResource::class,
        name: 'calendify_collections_list',
        provider: AuthoredListProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['catalogue_family'], 'summary' => 'discovery.catalogue.family.summary', 'description' => 'discovery.catalogue.description', 'response' => 'catalogue_page']],
    ),
    new Post(
        uriTemplate: '/collections',
        openapi: new Operation(
            summary: 'Create a calendar/schedule/programme',
            description: 'The type identifies the installed built-in or extension capability. Core rejects a type from another resource family, rechecks current creation/publishing/context authority and preserves atomic data, audit and read-metadata maintenance. Returns the currently readable representation, or safe UUID/version acknowledgement for a blind manager, with aggregate ETag and canonical Location. An optional client-supplied creationId makes duplicate creation conflict instead of allocating another identity; ordinary POST without it has no implicit replay service.',
        ),
        input: CreatePublicationInput::class,
        output: self::class,
        read: false,
        name: 'calendify_collection_create',
        processor: CreatePublicationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'example' => 'collection_creation']],
    ),
    new Get(
        uriTemplate: '/collections/{collection}/entries',
        uriVariables: ['collection' => new Link(fromClass: self::class, identifiers: ['id'])],
        openapi: new Operation(
            summary: 'Read authored entries and their placement identities',
            description: 'Current collection and entry read access, without requiring collection management. Direct entries only, no date window or occurrence expansion. Repeated placements remain distinct. Hidden children do not contribute identities, totals or continuations. Use after and limit for UUID-ordered paging.',
        ),
        output: MembershipPageResource::class,
        name: 'calendify_collection_entries',
        provider: MembershipPageProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
    ),
    new Patch(
        uriTemplate: '/collections/{id}',
        inputFormats: ['json' => ['application/json'], 'xml' => ['application/xml', 'text/xml']],
        openapi: new Operation(
            summary: 'Atomically update ordinary authored fields',
            description: 'One sparse JSON/XML object supports title, slug, summary, body, visibility, state, categories, mainCollection, inheritanceMode, propagateVisibility and the installed type payload. Omitted members remain unchanged; null clears optional text or the main collection. Structured authored values are complete replacements, not recursive merges. The locale query selects the stored translation (default en); a new translation requires a title. Only actual changes rewrite authored data or invalidate temporal results. Ownership, memberships and media retain separate relationship operations. If-Match is required, using the aggregate ETag returned by a read or a previous write. A successful write returns its new ETag and the currently readable representation, or a safe acknowledgement when the manager cannot read it. All current capability and field grants are checked; any invalid/unauthorized member or stale version rolls back the entire update. A readable no-op retains its version; blind command acknowledgements do not reveal equality.',
        ),
        input: CollectionPatchInput::class,
        output: self::class,
        read: false,
        name: 'calendify_collection_update',
        processor: AuthoredPatchProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication', 'example' => 'collection_update']],
    ),
    new Put(
        uriTemplate: '/collections/{id}/rooms',
        input: RoomInput::class,
        output: WriteAcknowledgement::class,
        read: false,
        name: 'calendify_collection_rooms_replace',
        processor: RoomProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/context',
        output: PublicationContextResource::class,
        name: 'calendify_collection_context',
        provider: 'calendify.api.collections.context',
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['publication_context'], 'summary' => 'publishing.publicationContext.summary', 'description' => 'publishing.publicationContext.description', 'response' => 'publication_context']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/context-collections',
        output: ContextCollectionsResource::class,
        name: 'calendify_collection_context_collections',
        provider: 'calendify.api.collections.context',
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'publishing.contextCollections.description', 'response' => 'context_collections']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/media',
        output: MediaViewsResource::class,
        name: 'calendify_collection_media',
        provider: MediaContextProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'media.assetRead.description']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/media/{slot}/image',
        outputFormats: ['png' => ['image/png']],
        output: false,
        serialize: false,
        name: 'calendify_collection_media_image',
        provider: MediaContextProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'media.assetRead.description', 'response' => 'media_image']],
    ),
    new Put(
        uriTemplate: '/collections/{id}/media',
        input: MediaUseInput::class,
        output: WriteAcknowledgement::class,
        read: false,
        name: 'calendify_collection_media_place',
        processor: 'calendify.api.collections.media',
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Post(
        uriTemplate: '/collections/{id}/media/remove',
        status: 200,
        input: MediaRemoveUseInput::class,
        output: WriteAcknowledgement::class,
        read: false,
        name: 'calendify_collection_media_remove',
        processor: 'calendify.api.collections.media',
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/deletion-plan',
        openapi: new Operation(
            summary: 'Read current deletion preconditions',
            description: 'Current deletion/reference authority is required. Optional titles require independent read permission. Returns exact target and affected-reference versions, not future authority; the locale query parameter affects only an authorized optional title.',
            parameters: [
                new Parameter('locale', 'query', required: false, schema: [
                    'type' => 'string',
                    'maxLength' => 35,
                    'default' => 'en',
                ]),
            ],
        ),
        output: DeletionPreviewResource::class,
        name: 'calendify_collection_deletion_preview',
        provider: 'calendify.api.collections.deletion_preview',
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Delete(
        uriTemplate: '/collections/{id}',
        status: 204,
        openapi: new Operation(
            summary: 'Delete this collection globally',
            description: 'Send the aggregate ETag in If-Match with no request body. Core checks current target/related permissions and dependent-reference consistency inside the write transaction; stale target versions return412, missing conditions428 and blocking dependencies409. Optional deletion-plan is a read-only confirmation preview. Use POST /deletions for a genuine multi-root operation. Removing a collection membership remains a different operation and preserves the entry.',
        ),
        input: false,
        output: false,
        read: false,
        deserialize: false,
        name: 'calendify_collection_delete',
        processor: PublicationDeletionProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Get(
        uriTemplate: '/publishers/{publisher}/collections/{slug}',
        uriVariables: [
            'publisher' => new Link(fromClass: AccountProfileResource::class, identifiers: ['id']),
            'slug' => new Link(fromClass: self::class, identifiers: ['slug']),
        ],
        openapi: new Operation(
            summary: 'Resolve a publisher-local collection slug',
        ),
        name: 'calendify_collection_resolve',
        provider: PublicationProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['publication_locale'], 'description' => 'identity-access.publicationAddress.description']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/category-choices',
        output: CategoryPageResource::class,
        name: 'calendify_collection_category_choices',
        provider: CategoryProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Category choices for editing this collection, derived from current manage, field and use authority. No publication preview. Requires a bearer token.',
        ),
    ),
    new Get(
        uriTemplate: '/collections/{id}/room-choices',
        output: LocationPageResource::class,
        name: 'calendify_room_choices',
        provider: LocationProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Location choices for the room field of this collection, derived from current manage, field and use authority. Requires a bearer token.',
        ),
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class CollectionResource extends AuthoredResource {}
