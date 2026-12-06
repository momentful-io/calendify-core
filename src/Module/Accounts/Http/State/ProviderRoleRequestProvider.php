<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\ProviderRoleRequestsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderRoleRequestPageResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<ProviderRoleRequestPageResource> */
final readonly class ProviderRoleRequestProvider implements ProviderInterface
{
    public function __construct(private ProviderRoleRequestsInterface $requests, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ProviderRoleRequestPageResource {
        if (!$operation instanceof HttpOperation) {
            throw new InvalidInput('request.invalid');
        }
        $query = $this->context->request()->query->all();
        if ([] !== array_diff(array_keys($query), ['after', 'pageSize']) || !\is_string($query['after'] ?? '')
            || !\is_string($query['pageSize'] ?? '25')
            || !preg_match('/\A[1-9][0-9]?\z/', $query['pageSize'] ?? '25')) {
            throw new InvalidInput('request.invalid');
        }
        $after = isset($query['after']) ? Identity::fromString($query['after']) : null;
        $limit = (int) ($query['pageSize'] ?? '25');
        $actor = $this->context->actor(true);
        $page = '/provider-role-requests/pending' === $operation->getUriTemplate()
            ? $this->requests->pending($actor, $after, $limit) : $this->requests->mine($actor, $after, $limit);

        return ProviderRoleRequestPageResource::from($page);
    }
}
