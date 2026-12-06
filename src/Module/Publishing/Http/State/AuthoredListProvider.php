<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Shared\Http\ApiContext;
use LogicException;

/** @implements ProviderInterface<CataloguePageResource> */
final readonly class AuthoredListProvider implements ProviderInterface
{
    public function __construct(private CalendifyApi $api, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CataloguePageResource
    {
        $kind = match ($operation->getName()) {
            'calendify_entries_list' => 'content',
            'calendify_collections_list' => 'collection',
            default => throw new LogicException('api.invalid_authored_list'),
        };
        $this->context->unconditional();
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $page = $this->api
            ->forKind(PublicationKind::from($kind))->list(
                $this->context->actor(),
                CatalogueQueryInput::resource($this->context->request(), $kind),
            );

        return CataloguePageResource::from($page);
    }
}
