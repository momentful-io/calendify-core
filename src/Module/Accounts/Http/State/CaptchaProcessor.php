<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Http\Resource\CaptchaIssueInput;
use Calendify\Core\Module\Accounts\Http\Resource\CaptchaResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed,CaptchaResource> */
final readonly class CaptchaProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?CaptchaInterface $captcha = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): CaptchaResource {
        $captcha = $this->captcha ?? throw new HttpException(503, 'capability.unavailable');
        $this->context->unconditional();
        if (!$data instanceof CaptchaIssueInput || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $challenge = $captcha->issue(
            $data->purpose,
            new ClientAddress(
                $this->context
                    ->request()->getClientIp() ?? '',
            ),
            $data->locale,
        );

        return new CaptchaResource(
            $challenge->id, $challenge->purpose->value, $challenge->expiresAt->format('c'), $challenge->locale,
            $this->context->captchaLocation($challenge->id),
        );
    }
}
