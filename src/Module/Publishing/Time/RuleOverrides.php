<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;

/** Keyset/preflight before bounded full patch reads; caller holds the owning publication/rule locks.
 * @internal
 */
final readonly class RuleOverrides
{
    public function __construct(private RuleQueries $ruleQueries, private bool $temporalOnly = false) {}

    /**
     * @param list<array<string, mixed>> $rules
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function load(array $rules): array
    {
        $after = null;
        $overrides = [];
        do {
            $sizes = $this->ruleQueries->overrideSizes($rules, $after);
            foreach ($sizes as $size) {
                if ((int) $size['patch_bytes'] > 65536) {
                    throw new InvalidInput('time.exception_too_large');
                }
            }
            $this->append($sizes, $overrides);
            $last = end($sizes);
            $after = false === $last ? null : [(string) $last['rule_id'], (string) $last['original_key']];
        } while (500 === \count($sizes));

        return $overrides;
    }

    /**
     * @param list<array<string, mixed>> $sizes
     * @param array<string, list<array<string, mixed>>> $overrides
     */
    private function append(array $sizes, array &$overrides): void
    {
        if ([] === $sizes) {
            return;
        }
        $rows = $this->ruleQueries->overrideRows($sizes, $this->temporalOnly);
        if (\count($rows) !== \count($sizes)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        foreach ($rows as $row) {
            $overrides['r' . $row['rule_id']][] = $row;
        }
    }
}
