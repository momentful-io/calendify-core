<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Publishing\Http\Resource\PublisherEditingResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<PublisherEditingResource> */
final readonly class PublisherEditingProvider implements ProviderInterface
{
    public function __construct(private EditorialWorkspaceInterface $editorial, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): PublisherEditingResource {
        $this->context->unconditional();
        $query = CatalogueQueryInput::query($this->context->request(), ['type', 'context']);
        if (isset($query['context']) && !isset($query['type'])) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $view = isset($query['type']) ? $this->editorial->creation(
            $actor,
            $id,
            $query['type'],
            isset($query['context']) ? Identity::fromString($query['context']) : null,
        )
            : $this->editorial->publisher($actor, $id);
        $this->context->request()->attributes->set('_calendify_private_read', true);

        return PublisherEditingResource::from($view);
    }
}
