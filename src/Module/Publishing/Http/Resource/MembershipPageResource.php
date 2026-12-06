<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Publishing\Dto\MembershipItem;
use Calendify\Core\Api\Publishing\Dto\MembershipPage;
use Calendify\Core\Module\Publishing\Http\State\MembershipPageProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/collections/{collection}/memberships',
        uriVariables: ['collection' => new Link(fromClass: CollectionResource::class, identifiers: ['id'])],
        openapi: new Operation(
            summary: 'List readable direct collection placements for management',
            description: 'Current collection-management authority and independent root/child read admission. UUID-ordered, including undated and repeated placements, independently of temporal display windows. Hidden children contribute no identity, count or continuation. A blind manager receives previewAvailable=false and no relationships. Versions/capabilities are current hints, never authority. Use the collection aggregate ETag from this inventory, the collection read or a preceding write for conditional mutations. Private/no-store.',
            parameters: [
                new Parameter('locale', 'query', 'Requested child title language.', false, schema: [
                    'type' => 'string',
                    'maxLength' => 35,
                ]),
                new Parameter('after', 'query', 'Last returned placement UUID.', false, schema: [
                    'type' => 'string',
                    'format' => 'uuid',
                ]),
                new Parameter('limit', 'query', 'Default 30, maximum 100.', false, schema: [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                ]),
            ],
        ),
        name: 'calendify_membership_page',
        provider: MembershipPageProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class MembershipPageResource
{
    /** @param list<array<string,mixed>> $items */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $version,
        public bool $previewAvailable,
        public array $items,
        public ?string $next,
    ) {}

    public static function from(MembershipPage $page): self
    {
        return new self(
            (string) $page->id,
            $page->version,
            $page->previewAvailable,
            array_map(static fn(MembershipItem $item): array
                => [
                    'id' => (string) $item->id,
                    'child' => [
                        'id' => (string) $item->child->id,
                        'kind' => $item->child->kind->value,
                        'type' => $item->child->type,
                        'title' => $item->child->title,
                        'titleLocale' => $item->child->titleLocale,
                    ],
                    'contentVersion' => $item->contentVersion,
                    'position' => $item->position,
                    'offsetDays' => $item->offsetDays,
                    'offsetSeconds' => $item->offsetSeconds,
                    'canRemove' => $item->canRemove,
                    'canDelete' => $item->canDelete,
                    'clearsMain' => $item->clearsMain,
                ], $page->items),
            $page->next,
        );
    }
}
