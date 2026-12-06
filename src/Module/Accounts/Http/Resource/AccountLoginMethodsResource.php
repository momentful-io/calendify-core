<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Accounts\Http\State\AccountLoginMethodsProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/login-methods', provider: AccountLoginMethodsProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Current human account login-method references and configured capabilities only; no provider subjects/contact/profile. Private/no-store. Use the version and selected usable link to start a purpose-bound proof.',
        ),
    ),
], paginationEnabled: false)]
final readonly class AccountLoginMethodsResource
{
    /** @param list<array{id:string,provider:string,type:?string,enabled:bool,can_reauthenticate:bool}> $providers
     * @param list<array{key:string,type:string}> $available_providers
     */
    public function __construct(
        public string $version,
        public bool $has_local_password,
        public array $providers,
        public array $available_providers = [],
    ) {}
}
