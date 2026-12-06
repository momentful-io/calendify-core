<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderAuthorization;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use DomainException;
use SensitiveParameter;

/** Only external OAuth transport is replaced; actual Core identity/session writes still run. */
final class SyntheticSocialBrowser implements SocialBrowserProvider
{
    private ?ProviderAuthorization $pending = null;

    public function type(): string
    {
        return 'github';
    }

    public function authorization(
        #[SensitiveParameter] string $state,
        bool $reauthenticate = false,
    ): ProviderAuthorization {
        return $this->pending = new ProviderAuthorization(
            'https://provider.invalid/synthetic',
            $state,
            reauthentication: $reauthenticate,
        );
    }

    public function identity(
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] ProviderAuthorization $authorization,
    ): ProviderIdentity {
        if ('synthetic-complete' !== $code || $authorization !== $this->pendingAuthorization()) {
            throw new DomainException('social.invalid_state');
        }
        $this->pending = null;

        return new ProviderIdentity($this->key(), 'synthetic-kernel-subject');
    }

    public function pendingAuthorization(): ProviderAuthorization
    {
        return $this->pending ?? throw new DomainException('social.invalid_state');
    }

    public function key(): string
    {
        return 'synthetic.github';
    }
}
