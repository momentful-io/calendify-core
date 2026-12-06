<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use League\OAuth2\Client\Provider\Google;

/** Provider protocol stays with League; request only the identity scope and S256 PKCE. @internal */
final class GoogleProvider extends Google
{
    use ProviderPkce;

    /** @return list<string> */
    protected function getDefaultScopes(): array
    {
        return ['openid'];
    }
}
