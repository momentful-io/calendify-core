<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Doctrine\DBAL\ArrayParameterType;

/** Required standard-fixed public subset; shared facts never widen a precise mark to a whole content.
 * @internal
 */
final readonly class PersonalFixedSelection
{
    /** @var array<string,true> */
    public array $contents;
    /** @var list<string> */
    public array $whole;
    /** @var list<string> */
    public array $rules;

    public function __construct(PersonalReadPlan $plan, private SelectionQueries $selectionQueries)
    {
        $wholeIds = [];
        foreach (array_keys($plan->wholePublic) as $key) {
            $wholeIds[] = (string) $plan->publicContents[$key]['id'];
        }
        $exact = $this->exactRules($plan);
        $exceptional = $this->exceptional(whole: $wholeIds, rules: $exact);
        $contents = array_diff_key($plan->publicContents, $exceptional);
        $this->contents = array_fill_keys(array_keys($contents), true);
        $whole = [];
        foreach ($contents as $key => $row) {
            if (isset($plan->wholePublic[$key])) {
                $whole[] = (string) $row['id'];
            }
        }
        $this->whole = $whole;
        $this->rules = $this->exactRules($plan, $this->contents);
    }

    /** @param array<string,true>|null $contents
     * @return list<string>
     */
    private function exactRules(PersonalReadPlan $plan, ?array $contents = null): array
    {
        $rules = [];
        foreach ($plan->selections as $selection) {
            if (null !== $selection->runKey || null === $selection->seriesKey
                || isset(
                    $plan->wholePublic['p' . $selection->publicationKey],
                )) {
                continue;
            }
            if (null !== $contents && !isset($contents['p' . $selection->publicationKey])) {
                continue;
            }
            $rules['r' . $selection->seriesKey] = $selection->seriesKey;
        }

        return array_values($rules);
    }

    /** @param list<string> $whole
     * @param list<string> $rules
     *
     * @return array<string,true>
     */
    private function exceptional(array $whole, array $rules): array
    {
        return $this->selectionQueries->exceptional($whole, $rules);
    }

    /** @return array{string,list<mixed>,list<ArrayParameterType>} Authoritative rule alias r. */
    public function sourceScope(): array
    {
        return SelectionQueries::sourceScope($this->whole, $this->rules);
    }
}
