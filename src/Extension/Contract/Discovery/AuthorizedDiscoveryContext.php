<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Discovery;

use Closure;

/** Request-local access to the focused Core query, never an authorization claim or SQL adapter. */
final class AuthorizedDiscoveryContext
{
    private ?DiscoveryPage $issued = null;

    /** @param Closure(string):DiscoveryPage $reader
     * @param Closure(Closure(list<DiscoveryCandidate>):array<array-key,mixed>):DiscoveryPage $permutedReader
     */
    public function __construct(private readonly Closure $reader, private readonly Closure $permutedReader) {}

    public function read(string $sort): DiscoveryPage
    {
        return $this->issued = ($this->reader)($sort);
    }

    /** Reorder the complete admitted set; Core rejects omissions, duplicates and foreign keys.
     * @param Closure(list<DiscoveryCandidate>):array<array-key,mixed> $ranking
     */
    public function permute(Closure $ranking): DiscoveryPage
    {
        return $this->issued = ($this->permutedReader)($ranking);
    }

    public function issued(DiscoveryPage $page): bool
    {
        return $this->issued === $page;
    }
}
