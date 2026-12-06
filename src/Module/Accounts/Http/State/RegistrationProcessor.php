<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\RegistrationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Http\Resource\ConfirmationResendInput;
use Calendify\Core\Module\Accounts\Http\Resource\EmailConfirmationInput;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed,null> */
final readonly class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?RegistrationInterface $registration = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $registration = $this->registration ?? throw new HttpException(503, 'capability.unavailable');
        if (!$this->context->request()->isSecure()) {
            throw new HttpException(400, 'request.https_required');
        }
        $this->context->unconditional();
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $address = new ClientAddress($this->context->request()->getClientIp() ?? '');
        if ($data instanceof RegistrationInput) {
            $registration->request($data, $address);
        } elseif ($data instanceof EmailConfirmationInput) {
            $registration->confirm($data->token(), $address);
        } elseif ($data instanceof ConfirmationResendInput) {
            $registration->resend($data->email(), $address, $data->captcha);
        } else {
            throw new InvalidInput('request.invalid');
        }

        return null;
    }
}
