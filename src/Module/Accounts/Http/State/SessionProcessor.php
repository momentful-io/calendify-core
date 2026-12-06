<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\HumanAccessInterface as HumanAccess;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Http\Resource\PasswordInput;
use Calendify\Core\Module\Accounts\Http\Resource\RefreshInput;
use Calendify\Core\Module\Accounts\Http\Resource\SessionResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed, SessionResource> */
final readonly class SessionProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?HumanAccess $access = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): SessionResource {
        if (null === $this->access) {
            throw new HttpException(503, 'capability.unavailable');
        }
        $this->context->unconditional();
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $address = new ClientAddress($this->context->request()->getClientIp() ?? '');
        $session = match (true) {
            $data instanceof PasswordInput => $this->access->password($data->identifier(), $data->password(), $address),
            $data instanceof RefreshInput => $this->access->refresh($data->refresh_token(), $address),
            default => throw new InvalidInput('request.invalid'),
        };
        $this->context->request()->attributes->set('_calendify_authenticated_actor', (string) $session->actor->id);

        return new SessionResource(
            $session->access->reveal(), 'Bearer', $session->access->expiresAt->format('Y-m-d\TH:i:s.uP'),
            $session->refresh->reveal(), $session->refreshExpiresAt->format('Y-m-d\TH:i:s.uP'),
        );
    }
}
