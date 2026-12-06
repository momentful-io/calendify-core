<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Freshness;

use Calendify\Core\Api\Exception\InvalidInput;

/** Trusted optional assurance only; mandatory domain/security checks cannot be disabled here. */
final readonly class ReadChecks
{
    /** @var list<string> */
    public array $selected;

    /** @param array<mixed> $selected Validate operator-supplied decoded configuration before use. */
    public function __construct(array $selected)
    {
        if (!array_is_list($selected) || array_filter($selected, \is_string(...)) !== $selected
            || \count($selected) !== \count(array_unique($selected))
            || [] !== array_diff($selected, ['source', 'derived'])
            || (\in_array('derived', $selected, true) && !\in_array('source', $selected, true))) {
            throw new InvalidInput('freshness.invalid_checks');
        }
        // Explicit dependency order, independent of the operator's spelling order.
        $this->selected = array_values(array_intersect(['source', 'derived'], $selected));
    }

    public static function preset(FreshnessPolicy $policy): self
    {
        return new self(FreshnessPolicy::VerifyOnRead === $policy ? ['source', 'derived'] : []);
    }

    /** @return array<string, mixed> Safe effective operator contract, never a permission verdict. */
    public function guarantees(): array
    {
        return [
            'checks' => $this->selected,
            'external_source_verification' => $this->source(),
            'derived_state_verification' => $this->derived(),
            'cost' => $this->source() ? 'required-source scan; general evaluation remains bounded'
                : 'Core-maintained classification; source discovery on miss',
            'current_authorization' => true,
            'complete_temporal_output' => true,
        ];
    }

    public function source(): bool
    {
        return \in_array('source', $this->selected, true);
    }

    public function derived(): bool
    {
        return \in_array('derived', $this->selected, true);
    }
}
