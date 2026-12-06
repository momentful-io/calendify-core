<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderAuthorization;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialProvider;
use DomainException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Synthetic in-process host state around the actual native protocol; no HTTP/session/deployment claim. */
final class InProcessSocialBrowser implements SocialBrowserProvider
{
    private ?ProviderAuthorization $pending = null;
    private int $expires = 0;

    public function __construct(private readonly SocialProvider $protocol, private readonly ClockInterface $clock) {}

    public function key(): string
    {
        return $this->protocol->key();
    }

    public function type(): string
    {
        return $this->protocol->type();
    }

    public function authorization(
        #[SensitiveParameter] string $state,
        bool $reauthenticate = false,
    ): ProviderAuthorization {
        $this->pending = $this->protocol->authorization($state, $reauthenticate);
        $this->expires = $this->clock->now()->getTimestamp() + 300;

        return $this->pending;
    }

    public function identity(
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] ProviderAuthorization $authorization,
    ): ProviderIdentity {
        if ($this->pendingAuthorization() !== $authorization) {
            throw new DomainException('social.invalid_state');
        }
        $this->pending = null;

        return $this->protocol->identity($code, $authorization);
    }

    public function pendingAuthorization(): ProviderAuthorization
    {
        if (null === $this->pending || $this->clock->now()->getTimestamp() >= $this->expires) {
            throw new DomainException('social.invalid_state');
        }

        return $this->pending;
    }
}
