<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Module\Accounts\Http\Resource\SocialAuthorizationResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialStartInput;
use Calendify\Core\Module\Accounts\Http\SocialContext;

/** @implements ProcessorInterface<mixed,SocialAuthorizationResource> */
final readonly class SocialAuthorizationProcessor implements ProcessorInterface
{
    public function __construct(private SocialContext $social) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): SocialAuthorizationResource {
        if (!$data instanceof SocialStartInput) {
            throw new InvalidInput('request.invalid');
        }

        return $this->social->begin((string) ($uriVariables['provider'] ?? ''), $data);
    }
}
