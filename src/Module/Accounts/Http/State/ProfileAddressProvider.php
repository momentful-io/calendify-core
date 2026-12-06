<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\IdentityAccess\ProfileAddressesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Accounts\Http\Resource\ProfileAddressResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<ProfileAddressResource>
 */
final readonly class ProfileAddressProvider implements ProviderInterface
{
    public function __construct(private ProfileAddressesInterface $addresses, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ?ProfileAddressResource {
        $this->context->unconditional();
        QuerySyntax::validate($this->context->request(), []);
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $actor = $this->context->actor();
        $address = 'calendify_profile_address_resolve' === $operation->getName()
            ? $this->addresses->resolve($actor, (string) ($uriVariables['slug'] ?? ''))
            : $this->addresses->get($actor, Identity::fromString((string) ($uriVariables['id'] ?? '')));

        return null === $address ? null : ProfileAddressResource::from($address);
    }
}
