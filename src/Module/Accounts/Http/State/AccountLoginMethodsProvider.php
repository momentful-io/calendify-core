<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Module\Accounts\Http\ProviderProofContext;
use Calendify\Core\Module\Accounts\Http\Resource\AccountLoginMethodsResource;

/** @implements ProviderInterface<AccountLoginMethodsResource> */
final readonly class AccountLoginMethodsProvider implements ProviderInterface
{
    public function __construct(private ProviderProofContext $state) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): AccountLoginMethodsResource {
        return $this->state->loginMethods();
    }
}
