<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderLinkResultResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderProofResource;
use Calendify\Core\Module\Accounts\Http\Resource\SessionResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialCompleteInput;
use Calendify\Core\Module\Accounts\Http\SocialContext;

/**
 * Both browser callback and explicit body completion use the same proof/lifecycle boundary.
 *
 * @implements ProviderInterface<SessionResource|ProviderProofResource|ProviderLinkResultResource>
 * @implements ProcessorInterface<mixed,SessionResource|ProviderProofResource|ProviderLinkResultResource>
 */
final readonly class SocialCompletionState implements ProviderInterface, ProcessorInterface
{
    public function __construct(private SocialContext $social) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): SessionResource
    |ProviderProofResource
    |ProviderLinkResultResource
    {
        return $this->social->complete((string) ($uriVariables['provider'] ?? ''));
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): SessionResource|ProviderProofResource|ProviderLinkResultResource {
        if (!$data instanceof SocialCompleteInput) {
            throw new InvalidInput('request.invalid');
        }

        return $this->social->complete((string) ($uriVariables['provider'] ?? ''), $data);
    }
}
