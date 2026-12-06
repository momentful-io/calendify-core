<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Publishing\PublicationStateApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** @implements ProviderInterface<PublicationResource> */
final readonly class PublicationStateProvider implements ProviderInterface
{
    public function __construct(private PublicationStateApiInterface $states, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?PublicationResource
    {
        QuerySyntax::validate($this->context->request(), []);
        $state = $this->states->get(
            $this->context->actor(),
            Identity::fromString((string) ($uriVariables['id'] ?? '')),
        );
        if (null === $state) {
            return null;
        }
        $this->context->request()->attributes->set('_calendify_version', $state->version);
        $this->context->request()->attributes->set(
            '_calendify_write_etag',
            EntityTags::aggregateTag('publication', $state->id, $state->version),
        );
        $this->context->request()->attributes->set('_calendify_private_read', true);

        return PublicationResource::from($state);
    }
}
