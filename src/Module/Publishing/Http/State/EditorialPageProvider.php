<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Publishing\Http\Resource\EditorialPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationEditingResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublisherEditingResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<EditorialPageResource> */
final readonly class EditorialPageProvider implements ProviderInterface
{
    public function __construct(private EditorialWorkspaceInterface $editorial, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): EditorialPageResource
    {
        $this->context->unconditional();
        $publishers = 'calendify_editorial_publishers' === $operation->getName();
        $query = CatalogueQueryInput::query(
            $this->context->request(),
            $publishers ? ['after', 'limit'] : ['after', 'limit', 'locale', 'type'],
        );
        if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '30')) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $after = isset($query['after']) ? Identity::fromString($query['after']) : null;
        $limit = (int) ($query['limit'] ?? 30);
        $this->context->request()->attributes->set('_calendify_private_read', true);
        if ($publishers) {
            $page = $this->editorial->publishers($actor, $after, $limit);

            return new EditorialPageResource(
                array_map(PublisherEditingResource::from(...), $page->items),
                $page->nextAfter,
                $page->canCreatePublisher,
            );
        }
        $page = $this->editorial->publications(
            $actor,
            Identity::fromString((string) ($uriVariables['id'] ?? '')),
            $query['locale'] ?? 'en',
            $after,
            $limit,
            $query['type'] ?? null,
        );

        return new EditorialPageResource(
            array_map(PublicationEditingResource::from(...), $page->items),
            $page->nextAfter,
            $page->canCreatePublisher,
        );
    }
}
