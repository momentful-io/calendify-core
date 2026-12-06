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
use Calendify\Core\Module\Publishing\Http\State\PersonProvider;
use Calendify\Core\Module\Publishing\Http\State\PublicationDeletionProcessor;
use Calendify\Core\Module\Publishing\Http\State\PublicationProvider;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;

#[ApiResource(shortName: 'Entry', operations: [
    new Get(
        uriTemplate: '/entries/{id}', openapi: new Operation(
            summary: 'Read one individual event/session/programme entry',
            description: 'Ordinary current read rights apply. A UUID belonging to another resource family returns the same opaque404 as an inaccessible or absent object. Only the optional locale query parameter is supported.',
        ), name: 'calendify_entry_read',
        provider: PublicationProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
    ),
    new Get(
        uriTemplate: '/entries',
        openapi: new Operation(
        ),
        output: CataloguePageResource::class,
        name: 'calendify_entries_list',
        provider: AuthoredListProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['catalogue_family'], 'summary' => 'discovery.catalogue.family.summary', 'description' => 'discovery.catalogue.description', 'response' => 'catalogue_page']],
    ),
    new Post(
        uriTemplate: '/entries',
        openapi: new Operation(
            summary: 'Create an individual event/session/programme entry',
            description: 'The type identifies the installed built-in or extension capability. Core rejects a type from another resource family, rechecks current creation/publishing/context authority and preserves atomic data, audit and read-metadata maintenance. Returns the currently readable representation, or safe UUID/version acknowledgement for a blind manager, with aggregate ETag and canonical Location. An optional client-supplied creationId makes duplicate creation conflict instead of allocating another identity; ordinary POST without it has no implicit replay service.',
        ),
        input: CreatePublicationInput::class,
        output: self::class,
        read: false,
        name: 'calendify_entry_create',
        processor: CreatePublicationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'example' => 'entry_creation']],
    ),
    new Patch(
        uriTemplate: '/entries/{id}',
        inputFormats: ['json' => ['application/json'], 'xml' => ['application/xml', 'text/xml']],
        openapi: new Operation(
            summary: 'Atomically update ordinary authored fields',
            description: 'One sparse JSON/XML object supports title, summary, body, visibility, state, categories, people, mainCollection, inheritanceMode and the installed type capabilities: time, timeSeries, website, location/locationId, details, payload and event relations. Omitted members remain unchanged; null clears optional text, website or location. Structured authored values are complete replacements, not recursive merges. The locale query selects the stored translation (default en); a new translation requires a title. A time replacement retains the existing single series identity. Only actual changes rewrite authored data or invalidate temporal results. Ownership, memberships and media retain separate relationship operations. If-Match is required, using the aggregate ETag returned by a read or a previous write. A successful write returns its new ETag and the currently readable representation, or a safe acknowledgement when the manager cannot read it. All current capability and field grants are checked; any invalid/unauthorized member or stale version rolls back the entire update. A readable no-op retains its version; blind command acknowledgements do not reveal equality.',
        ),
        input: EntryPatchInput::class,
        output: self::class,
        read: false,
        name: 'calendify_entry_update',
        processor: AuthoredPatchProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication', 'example' => 'entry_update']],
    ),
    new Get(
        uriTemplate: '/entries/{id}/context',
        output: PublicationContextResource::class,
        name: 'calendify_entry_context',
        provider: 'calendify.api.entries.context',
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['publication_context'], 'summary' => 'publishing.publicationContext.summary', 'description' => 'publishing.publicationContext.description', 'response' => 'publication_context']],
    ),
    new Get(
        uriTemplate: '/entries/{id}/context-collections',
        output: ContextCollectionsResource::class,
        name: 'calendify_entry_context_collections',
        provider: 'calendify.api.entries.context',
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'publishing.contextCollections.description', 'response' => 'context_collections']],
    ),
    new Get(
        uriTemplate: '/entries/{id}/media',
        output: MediaViewsResource::class,
        name: 'calendify_entry_media',
        provider: MediaContextProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'media.assetRead.description']],
    ),
    new Get(
        uriTemplate: '/entries/{id}/media/{slot}/image',
        outputFormats: ['png' => ['image/png']],
        output: false,
        serialize: false,
        name: 'calendify_entry_media_image',
        provider: MediaContextProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'description' => 'media.assetRead.description', 'response' => 'media_image']],
    ),
    new Put(
        uriTemplate: '/entries/{id}/media',
        input: MediaUseInput::class,
        output: WriteAcknowledgement::class,
        read: false,
        name: 'calendify_entry_media_place',
        processor: 'calendify.api.entries.media',
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Post(
        uriTemplate: '/entries/{id}/media/remove',
        status: 200,
        input: MediaRemoveUseInput::class,
        output: WriteAcknowledgement::class,
        read: false,
        name: 'calendify_entry_media_remove',
        processor: 'calendify.api.entries.media',
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Get(
        uriTemplate: '/entries/{id}/deletion-plan',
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
        name: 'calendify_entry_deletion_preview',
        provider: 'calendify.api.entries.deletion_preview',
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Delete(
        uriTemplate: '/entries/{id}',
        status: 204,
        openapi: new Operation(
            summary: 'Delete this entry globally',
            description: 'Send the aggregate ETag in If-Match with no request body. Core checks current target/related permissions and dependent-reference consistency inside the write transaction; stale target versions return412, missing conditions428 and blocking dependencies409. Optional deletion-plan is a read-only confirmation preview. Use POST /deletions for a genuine multi-root operation. Removing a collection membership remains a different operation and preserves the entry.',
        ),
        input: false,
        output: false,
        read: false,
        deserialize: false,
        name: 'calendify_entry_delete',
        processor: PublicationDeletionProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'publication']],
    ),
    new Get(uriTemplate: '/publishers/{publisher}/entries/{slug}', uriVariables: [
        'publisher' => new Link(fromClass: AccountProfileResource::class, identifiers: ['id']),
        'slug' => new Link(fromClass: self::class, identifiers: ['slug']),
    ], openapi: new Operation(
        summary: 'Resolve a publisher-local entry slug',
    ), name: 'calendify_entry_resolve', provider: PublicationProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['publication_locale'], 'description' => 'identity-access.publicationAddress.description']]),
    new Get(
        uriTemplate: '/entries/{id}/category-choices',
        output: CategoryPageResource::class,
        name: 'calendify_entry_category_choices',
        provider: CategoryProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Category choices for editing this entry, derived from current manage, field and use authority. No publication preview. Requires a bearer token.',
        ),
    ),
    new Get(
        uriTemplate: '/entries/{id}/location-choices',
        output: LocationPageResource::class,
        name: 'calendify_location_choices',
        provider: LocationProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Location choices for this entry, derived from current manage, field and use authority. Requires a bearer token.',
        ),
    ),
    new Get(
        uriTemplate: '/entries/{id}/person-choices',
        output: PersonPageResource::class,
        name: 'calendify_person_choices',
        provider: PersonProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Person choices for this entry, derived from current manage, field and use authority. No private publication preview. Requires a bearer token.',
        ),
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class EntryResource extends AuthoredResource {}
