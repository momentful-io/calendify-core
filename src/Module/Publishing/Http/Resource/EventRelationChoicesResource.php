<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\EventRelationChoices;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Module\Publishing\Http\State\EventRelationChoicesProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/entries/{id}/relation-choices',
        openapi: new Operation(
            summary: 'Read current event links and paged replacement choices',
            description: 'Requires current source management, event-link field rights, genuine ownership and read permission. Targets are independently readable owned events or events in the same readable Main collection. previewAvailable=false means that some current targets cannot be previewed; it never means an empty replacement. Standard catalogue text/date/place/category filters apply; competing context/schedule/similarity scopes are refused. Initial link time order is checked against the final object when saved. Private/no-store.',
        ),
        name: 'calendify_event_relation_choices',
        provider: EventRelationChoicesProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['event_relation_choices'], 'response' => 'event_relation_choices']],
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class EventRelationChoicesResource
{
    /** @param array<string,list<array{id:string,title:?string,titleLocale:?string}>> $current */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $version,
        public bool $previewAvailable,
        public array $current,
        #[ApiProperty(readableLink: true)] public CataloguePageResource $choices,
    ) {}

    public static function from(EventRelationChoices $view): self
    {
        $current = [];
        foreach (['follow-up', 'substitute'] as $kind) {
            $current[$kind] = array_map(
                static fn(PublicationLink $link): array => [
                    'id' => (string) $link->id,
                    'title' => $link->title,
                    'titleLocale' => $link->titleLocale,
                ],
                $view->current[$kind] ?? [],
            );
        }

        return new self(
            (string) $view->id,
            $view->version,
            $view->previewAvailable,
            $current,
            CataloguePageResource::from($view->choices),
        );
    }
}
