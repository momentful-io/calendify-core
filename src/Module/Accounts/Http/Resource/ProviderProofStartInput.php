<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

final readonly class ProviderProofStartInput
{
    public function __construct(public string $link, public string $purpose, public string $expectedVersion) {}
}
