<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Module\Accounts\Http\AccountSettingsPreconditions;
use Calendify\Core\Module\Accounts\Http\Resource\AccountSettingsResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<AccountSettingsResource> */
final readonly class AccountSettingsProvider implements ProviderInterface
{
    public function __construct(
        private AccountApiInterface $accounts,
        private ApiContext $context,
        private AccountSettingsPreconditions $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): AccountSettingsResource {
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $settings = $this->accounts->settings($this->context->actor(true));
        $this->state->expose($settings);

        return AccountSettingsResource::from($settings);
    }
}
