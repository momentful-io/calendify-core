<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\PasswordRecoveryInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Http\Resource\PasswordChangeInput;
use Calendify\Core\Module\Accounts\Http\Resource\PasswordResetInput;
use Calendify\Core\Module\Accounts\Http\Resource\ResetRequestInput;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed, null> */
final readonly class PasswordActionsProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?PasswordRecoveryInterface $recovery = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (null === $this->recovery) {
            throw new HttpException(503, 'capability.unavailable');
        }
        $this->context->unconditional();
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $address = new ClientAddress($this->context->request()->getClientIp() ?? '');
        match (true) {
            $data instanceof ResetRequestInput => $this->recovery->request($data->email(), $address, $data->captcha),
            $data instanceof PasswordResetInput => $this->recovery->reset($data->token(), $data->password(), $address),
            $data instanceof PasswordChangeInput => $this->recovery->change(
                $this->context->actor(true),
                $data->currentPassword(),
                $data->newPassword(),
                $address,
                $data->proof(),
            ),
            default => throw new InvalidInput('request.invalid'),
        };

        return null;
    }
}
