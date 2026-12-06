<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Catalogue;

use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Extension\Contract\Discovery\AuthorizedDiscoveryContext;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryCandidate;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryDefinition;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryPage;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryProvider;
use Calendify\Core\Extension\Contract\Discovery\SectionRequest;

/** Malformed trusted-extension outputs are deliberate test input, never production providers. */
final class DiscoveryRankingProvider implements DiscoveryProvider
{
    /** @var list<DiscoveryCandidate> */
    public array $seen = [];

    public function __construct(
        public string $mode = 'reverse',
        private string $version = '1',
        private ?string $foreignKey = null,
        private bool $requiresSeed = false,
        private string $key = 'fixture.reverse',
        private ?string $personal = null,
    ) {}

    public function describe(): DiscoveryDefinition
    {
        return new DiscoveryDefinition($this->key, $this->version, $this->requiresSeed, personal: $this->personal);
    }

    public function read(AuthorizedDiscoveryContext $context, SectionRequest $request): DiscoveryPage
    {
        if ('fabricate' === $this->mode) {
            return new CataloguePage([], 0, null, $request->locale);
        }
        if ('clone' === $this->mode) {
            return clone $context->read('newest');
        }

        return $context->permute(function (array $candidates): array {
            $this->seen = $candidates;
            $keys = array_map(static fn(DiscoveryCandidate $candidate): string => $candidate->key(), $candidates);
            sort($keys, SORT_STRING);
            $keys = 'ascending' === $this->mode ? $keys : array_reverse($keys);

            return match ($this->mode) {
                'omit' => \array_slice($keys, 1),
                'duplicate' => array_fill(0, \count($keys), $keys[0]),
                'foreign' => [$this->foreignKey, ...\array_slice($keys, 1)],
                'not-list' => ['unexpected' => $keys[0]],
                default => $keys,
            };
        });
    }
}
