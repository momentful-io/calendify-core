<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\LinkedProvidersInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderLinkInput;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderUnlinkInput;
use Calendify\Core\Module\Accounts\Http\Resource\SocialAuthorizationResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Closed transport only; current proof, target identity and final-method policy stay in Core.
 * Explicit request/result/current-actor/framework types describe this one REST command boundary.
 *
 * @implements ProcessorInterface<mixed,SocialAuthorizationResource|null>
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class LinkedProvidersProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?LinkedProvidersInterface $links = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ?SocialAuthorizationResource {
        $request = $this->context->request();
        $this->context->unconditional();
        if (!$request->isSecure() || [] !== $request->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $links = $this->links ?? throw new HttpException(503, 'capability.unavailable');
        $address = new ClientAddress($request->getClientIp() ?? '');
        if ($data instanceof ProviderLinkInput) {
            if (!$request->hasSession() || true === $request->attributes->get('_stateless')) {
                throw new HttpException(503, 'capability.unavailable');
            }

            return new SocialAuthorizationResource(
                $links->begin(
                    $actor,
                    $data->provider,
                    $data->expectedVersion,
                    $data->password(),
                    $address,
                    $data->proof(),
                ),
            );
        }
        if ($data instanceof ProviderUnlinkInput) {
            $links->unlink(
                $actor,
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                $data->expectedVersion,
                $data->password(),
                $address,
                $data->proof(),
            );

            return null;
        }
        throw new InvalidInput('request.invalid');
    }
}
