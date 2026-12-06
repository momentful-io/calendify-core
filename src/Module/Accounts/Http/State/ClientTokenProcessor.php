<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\ClientAccessInterface as ClientAccess;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Http\Resource\ClientTokenInput;
use Calendify\Core\Module\Accounts\Http\Resource\ClientTokenResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed, ClientTokenResource> */
final readonly class ClientTokenProcessor implements ProcessorInterface
{
    public function __construct(private ClientAccess $access, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ClientTokenResource {
        if (!$data instanceof ClientTokenInput) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        $token = $this->access->exchange(
            $data->credential(),
            new ClientAddress(
                $this->context
                    ->request()->getClientIp() ?? '',
            ),
        );

        $actor = $this->access->authenticate($token->reveal());
        $this->context->request()->attributes->set('_calendify_authenticated_actor', (string) $actor->id);

        return new ClientTokenResource($token->reveal(), 'Bearer', $token->expiresAt->format('Y-m-d\TH:i:s.uP'));
    }
}
