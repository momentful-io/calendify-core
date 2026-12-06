<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\ProviderRoleRequestsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderRoleRequestInput;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderRoleRequestResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderRoleReviewInput;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed, ProviderRoleRequestResource> */
final readonly class ProviderRoleRequestProcessor implements ProcessorInterface
{
    public function __construct(private ProviderRoleRequestsInterface $requests, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ProviderRoleRequestResource {
        if (!$operation instanceof HttpOperation) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $result = match ($operation->getUriTemplate()) {
            '/account/provider-role-requests' => $data instanceof ProviderRoleRequestInput ? $this->requests->request(
                $actor,
                $data->reason,
            ) : throw new InvalidInput('request.invalid'),
            '/account/provider-role-requests/{id}/withdraw' => $this->requests->withdraw(
                $actor,
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
            ),
            '/provider-role-requests/{id}/review' => $data instanceof ProviderRoleReviewInput ? $this->requests->review(
                $actor,
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                $data->approve,
                $data->expectedRoleVersion,
            ) : throw new InvalidInput('request.invalid'),
            default => throw new InvalidInput('request.invalid'),
        };

        return ProviderRoleRequestResource::from($result);
    }
}
