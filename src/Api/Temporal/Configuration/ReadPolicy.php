<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Configuration;

use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Freshness\ReadChecks;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;

/** Trusted complete view configuration, shared by every adapter; never request input. */
final readonly class ReadPolicy
{
    public ReadChecks $checks;
    public bool $checkOverride;

    public function __construct(
        public FreshnessPolicy $freshness = FreshnessPolicy::ControlledWrites,
        public PaginationPolicy $pagination = PaginationPolicy::LiveKeyset,
        ?ReadChecks $checks = null,
    ) {
        $this->checks = $checks ?? ReadChecks::preset($freshness);
        $this->checkOverride = null !== $checks;
    }

    /** Build the typed policy from trusted Symfony YAML/environment configuration.
     * @param array{freshness:string,pagination:string,checks:?list<string>} $configuration
     */
    public static function fromConfiguration(array $configuration): self
    {
        return new self(
            FreshnessPolicy::from($configuration['freshness']), PaginationPolicy::from($configuration['pagination']),
            null === $configuration['checks'] ? null : new ReadChecks($configuration['checks']),
        );
    }

    /** Native search permits corpus/rank movement independently of temporal pagination policy. */
    public function forSearch(): self
    {
        return PaginationPolicy::LiveKeyset === $this->pagination ? $this
            : new self($this->freshness, PaginationPolicy::LiveKeyset, $this->checkOverride ? $this->checks : null);
    }

    /** @return array<string,mixed> Effective operator/consumer contract, without persistence secrets. */
    public function describe(): array
    {
        return [
            'freshness' => $this->freshness->value,
            'pagination' => $this->pagination->value,
            'continuation' => PaginationPolicy::LiveKeyset === $this->pagination
                ? 'current keyset; changed entries can be omitted or repeated across pages'
                : 'restart on relevant readable semantic changes; no frozen snapshot',
        ] + $this->checks->guarantees();
    }
}
