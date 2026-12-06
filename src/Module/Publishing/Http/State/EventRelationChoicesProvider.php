<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Publishing\Http\Resource\EventRelationChoicesResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<EventRelationChoicesResource> */
final readonly class EventRelationChoicesProvider implements ProviderInterface
{
    public function __construct(private EntryApiInterface $entries, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): EventRelationChoicesResource {
        $this->context->unconditional();
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);

        return EventRelationChoicesResource::from(
            $this->entries->relationChoices(
                $this->context->actor(true),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                CatalogueQueryInput::resource($request, 'content'),
            ),
        );
    }
}
