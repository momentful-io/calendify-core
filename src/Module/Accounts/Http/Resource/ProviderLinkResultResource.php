<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

/** Plain non-session result; a changed credential set requires fresh signin. */
final readonly class ProviderLinkResultResource
{
    public function __construct(public string $provider_link, public string $provider, public bool $changed) {}
}
