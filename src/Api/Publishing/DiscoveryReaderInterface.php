<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\DiscoverySection;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;

/** Read installed discovery sections through current catalogue authority and configured selection policy. */
interface DiscoveryReaderInterface
{
    /** Enabled host sections only; this is configuration, not permission to read their content.
     * @return list<DiscoverySection>
     */
    public function sections(): array;

    /** Capability of the installed provider for this enabled section, without exposing package keys. */
    public function requiresSeed(string $section): bool;

    public function requiresAccount(string $section): bool;

    /** @param array<array-key,mixed> $exclude Bounded previously selected public identities, never authority. */
    public function read(
        ?AuthenticatedAccount $actor,
        string $section,
        string $locale = 'en',
        ?int $pageSize = null,
        ?string $cursor = null,
        ?string $seed = null,
        ?string $language = null,
        ?string $timezone = null,
        array $exclude = [],
        ?int $page = null,
    ): CataloguePage;
}
