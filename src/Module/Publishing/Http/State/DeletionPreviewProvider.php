<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\AuthoredPublicationsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Publishing\Http\Resource\DeletionPreviewResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<DeletionPreviewResource> */
final readonly class DeletionPreviewProvider implements ProviderInterface
{
    public function __construct(private AuthoredPublicationsInterface $publications, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): DeletionPreviewResource {
        $request = $this->context->request();
        QuerySyntax::validate($request, ['locale']);
        $query = $request->query->all();
        if ([] !== array_diff(array_keys($query), ['locale']) || !\is_string($query['locale'] ?? 'en')) {
            throw new InvalidInput('request.invalid');
        }
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $preview = $this->publications->planDeletion($this->context->actor(true), $id, $query['locale'] ?? 'en');
        $request->attributes->set('_calendify_private_read', true);
        $request->attributes->set('_calendify_version', $preview->plan->targets[(string) $id]);
        $request->attributes->set('_calendify_resource', (string) $id);

        return DeletionPreviewResource::from($preview);
    }
}
