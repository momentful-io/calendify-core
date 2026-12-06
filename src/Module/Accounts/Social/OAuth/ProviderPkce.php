<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

/** Exactly one maintained client owns a flow's verifier: League by default, KnpU when composed. @internal */
trait ProviderPkce
{
    private bool $externalPkce = false;

    public function delegatePkceToClient(): void
    {
        $this->externalPkce = true;
    }

    protected function getPkceMethod(): ?string
    {
        return $this->externalPkce ? null : self::PKCE_METHOD_S256;
    }
}
