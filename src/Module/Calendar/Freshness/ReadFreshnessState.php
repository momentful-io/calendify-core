<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Freshness;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Freshness\ReadChecks as PreparationChecks;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use SensitiveParameter;

/** Operation-local installation facts. The seal key is neither a read permission nor a DTO.
 * @internal
 */
final readonly class ReadFreshnessState
{
    public PreparationChecks $checks;
    private bool $checkOverride;

    public function __construct(
        public FreshnessPolicy $policy,
        public string $epoch,
        #[SensitiveParameter] private string $sealKey,
        public PaginationPolicy $pagination = PaginationPolicy::LiveKeyset,
        ?PreparationChecks $checks = null,
    ) {
        if (16 !== \strlen($epoch) || 32 !== \strlen($sealKey)) {
            throw new OperationFailed(
                'installation.read_freshness_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $this->checks = $checks ?? PreparationChecks::preset($policy);
        $this->checkOverride = null !== $checks;
    }

    public function seal(string $header, string $payload): string
    {
        $hash = hash_init('sha256', \HASH_HMAC, $this->sealKey);
        hash_update($hash, $header);
        hash_update($hash, $payload);

        return hash_final($hash, true);
    }

    public function view(): ReadPolicy
    {
        return new ReadPolicy($this->policy, $this->pagination, $this->checkOverride ? $this->checks : null);
    }

    public function withPolicy(ReadPolicy $policy): self
    {
        return new self(
            $policy->freshness,
            $this->epoch,
            $this->sealKey,
            $policy->pagination,
            $policy->checkOverride ? $policy->checks : null,
        );
    }
}
