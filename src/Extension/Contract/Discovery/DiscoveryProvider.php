<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Discovery;

/** Plugin contract for configured discovery selection using only the authorized context supplied by Core. */
interface DiscoveryProvider
{
    public function describe(): DiscoveryDefinition;

    public function read(AuthorizedDiscoveryContext $context, SectionRequest $request): DiscoveryPage;
}
