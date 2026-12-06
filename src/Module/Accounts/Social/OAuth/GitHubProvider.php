<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Github;
use League\OAuth2\Client\Token\AccessToken;

/** Public identity only: no private email, repository or organization permission. @internal */
final class GitHubProvider extends Github
{
    use ProviderPkce;

    /** @return list<string> */
    protected function getDefaultScopes(): array
    {
        return [];
    }

    /** Skip Github's optional /user/emails fallback: a stable public ID is sufficient.
     * @return array<string, mixed>
     */
    protected function fetchResourceOwnerDetails(AccessToken $token): array
    {
        return AbstractProvider::fetchResourceOwnerDetails($token);
    }
}
