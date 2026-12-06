<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\AccountIdentityInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Http\Resource\EmailChangeInput;
use Calendify\Core\Module\Accounts\Http\Resource\EmailConfirmationInput;
use Calendify\Core\Module\Accounts\Http\Resource\UsernameInput;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed, null> */
final readonly class AccountIdentityProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?AccountIdentityInterface $identity = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (null === $this->identity) {
            throw new HttpException(503, 'capability.unavailable');
        }
        $this->context->unconditional();
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $address = new ClientAddress($this->context->request()->getClientIp() ?? '');
        match (true) {
            $data instanceof UsernameInput => $this->identity->username(
                $this->context->actor(true),
                $data->expectedVersion,
                $data->username,
                $data->password(),
                $address,
                $data->proof(),
            ),
            $data instanceof EmailChangeInput => $this->identity->requestEmail(
                $this->context->actor(true),
                $data->expectedVersion,
                $data->email(),
                $data->password(),
                $address,
                $data->proof(),
            ),
            $data instanceof EmailConfirmationInput => $this->identity->confirmEmail($data->token(), $address),
            default => throw new InvalidInput('request.invalid'),
        };

        return null;
    }
}
