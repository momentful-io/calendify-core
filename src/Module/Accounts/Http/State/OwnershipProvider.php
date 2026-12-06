<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\OwnershipInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipOfferPageResource;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipOfferResource;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipRolePageResource;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipStateResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<OwnershipOfferResource|OwnershipOfferPageResource|OwnershipStateResource|OwnershipRolePageResource>
 * Public DTOs and current Core authority belong to this one thin transport projection.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class OwnershipProvider implements ProviderInterface
{
    public function __construct(private OwnershipInterface $ownership, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): OwnershipOfferResource
    |OwnershipOfferPageResource
    |OwnershipStateResource
    |OwnershipRolePageResource
    {
        if (!$operation instanceof HttpOperation) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $this->context->request()->attributes->set('_calendify_ownership_read', true);
        if ('/account/ownership-offers' === $operation->getUriTemplate()) {
            [$after, $limit] = $this->page();

            return OwnershipOfferPageResource::from($this->ownership->offers($actor, $after, $limit));
        }
        if ('/ownership/{kind}/{id}/roles' === $operation->getUriTemplate()) {
            [$after, $limit] = $this->page();
            $target = new OwnershipTarget(
                (string) ($uriVariables['kind'] ?? ''),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
            );

            return OwnershipRolePageResource::from($this->ownership->roles($actor, $target, $after, $limit));
        }
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        if ('/account/ownership-offers/{id}' === $operation->getUriTemplate()) {
            return OwnershipOfferResource::from($this->ownership->offer($actor, $id));
        }

        return OwnershipStateResource::from(
            $this->ownership->state($actor, new OwnershipTarget((string) ($uriVariables['kind'] ?? ''), $id)),
        );
    }

    /** @return array{?Identity,int} */
    private function page(): array
    {
        $query = $this->context->request()->query->all();
        if ([] !== array_diff(array_keys($query), ['after', 'pageSize']) || !\is_string($query['after'] ?? '')
            || !\is_string($query['pageSize'] ?? '25')
            || !preg_match('/\A[1-9][0-9]?\z/', $query['pageSize'] ?? '25')) {
            throw new InvalidInput('request.invalid');
        }

        return [
            isset($query['after']) ? Identity::fromString($query['after']) : null,
            (int) ($query['pageSize'] ?? '25'),
        ];
    }
}
