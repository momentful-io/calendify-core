<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use League\OAuth2\Client\Provider\Facebook;

/** No email/extended profile permission. Peer PKCE support is not inferred from sending S256. @internal */
final class FacebookProvider extends Facebook
{
    use ProviderPkce;

    /** @return list<string> */
    public function getDefaultScopes(): array
    {
        return ['public_profile'];
    }
}
