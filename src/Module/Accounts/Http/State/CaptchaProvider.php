<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProviderInterface<Response> */
final readonly class CaptchaProvider implements ProviderInterface
{
    public function __construct(private ApiContext $context, private ?CaptchaInterface $captcha = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $captcha = $this->captcha ?? throw new HttpException(503, 'capability.unavailable');
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $media = $captcha->media(
            (string) ($uriVariables['id'] ?? ''),
            new ClientAddress(
                $this->context
                    ->request()->getClientIp() ?? '',
            ),
        );
        if (null === $media) {
            throw new HttpException(404, 'resource.not_found');
        }

        return new Response($media['bytes'], headers: [
            'Content-Type' => $media['type'],
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
