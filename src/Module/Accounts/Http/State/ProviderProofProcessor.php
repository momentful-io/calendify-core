<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Module\Accounts\Http\ProviderProofContext;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderProofStartInput;
use Calendify\Core\Module\Accounts\Http\Resource\SocialAuthorizationResource;

/** @implements ProcessorInterface<mixed,SocialAuthorizationResource> */
final readonly class ProviderProofProcessor implements ProcessorInterface
{
    public function __construct(private ProviderProofContext $state) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): SocialAuthorizationResource {
        if (!$data instanceof ProviderProofStartInput) {
            throw new InvalidInput('request.invalid');
        }

        return $this->state->begin($data);
    }
}
