<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Module\Accounts\Http\Resource\SocialProvidersResource;
use Calendify\Core\Module\Accounts\Http\SocialContext;

/** @implements ProviderInterface<SocialProvidersResource> */
final readonly class SocialProvidersProvider implements ProviderInterface
{
    public function __construct(private SocialContext $social) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): SocialProvidersResource {
        return $this->social->providers();
    }
}
