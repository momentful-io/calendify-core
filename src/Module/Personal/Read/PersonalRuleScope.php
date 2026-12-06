<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalSelectionSource;
use LogicException;

/** Current required rules before payload reads; public originals stay distinct from run reasons.
 * @internal
 */
final readonly class PersonalRuleScope
{
    /** @var array<string, array<string, mixed>> */
    public array $owners;
    /** @var array<string, true> */
    private array $runContents;
    /** @var array<string, true> */
    private array $whole;
    /** @var array<string, string> */
    private array $series;
    /** @var array<string, string> */
    private array $seriesIdentities;
    /** @var array<string, true> */
    private array $wholeIdentities;
    /** @var array<string, SelectionTarget> */
    private array $targets;

    /** @param array<string, array<string, mixed>> $runs Distinct authorized/nonignored run content owners */
    public function __construct(PersonalReadPlan $plan, array $runs, bool $includePublic)
    {
        $this->runContents = array_fill_keys(array_keys($runs), true);
        $this->owners = $runs + ($includePublic ? $plan->publicContents : []);
        $this->whole = $includePublic ? $plan->wholePublic : [];
        $whole = [];
        foreach (array_keys($this->whole) as $key) {
            $whole[bin2hex((string) $plan->publicContents[$key]['public_uuid'])] = true;
        }
        [$series, $identities, $targets] = $includePublic ? $this->precise($plan->selections) : [[], [], []];
        $this->wholeIdentities = $whole;
        $this->series = $series;
        $this->seriesIdentities = $identities;
        $this->targets = $targets;
    }

    /**
     * @param list<PersonalSelectionSource> $selections
     *
     * @return array{array<string,string>,array<string,string>,array<string,SelectionTarget>}
     */
    private function precise(array $selections): array
    {
        $series = [];
        $identities = [];
        $targets = [];
        foreach ($selections as $selection) {
            if (null !== $selection->runKey || null === $selection->seriesKey) {
                continue;
            }
            $series['r' . $selection->seriesKey] = 'p' . $selection->publicationKey;
            $target = $selection->target;
            $identities[(string) $target->series] = (string) $target->publication;
            $digest = bin2hex($target->digest());
            if (isset($targets[$digest]) && !$targets[$digest]->sameAs($target)) {
                throw new OperationFailed('selection.hash_collision');
            }
            $targets[$digest] = $target;
        }

        return [$series, $identities, $targets];
    }

    public function requires(string $content, string $series, string $shape): bool
    {
        $key = 'p' . $content;

        return isset($this->runContents[$key])
            || ('relative' !== $shape
                && (isset($this->whole[$key])
                    || ($this->series['r' . $series] ?? null) === $key));
    }

    public function includes(SelectionTarget $target): bool
    {
        if (null !== $target->run) {
            throw new LogicException('reader.public_target_required');
        }
        if (isset($this->wholeIdentities[bin2hex($target->publication->bytes())])) {
            return true;
        }
        $selected = $this->targets[bin2hex($target->digest())] ?? null;

        return null !== $selected && $selected->sameAs($target);
    }

    public function publicRule(Identity $content, Identity $series): bool
    {
        return isset($this->wholeIdentities[bin2hex($content->bytes())])
            || ($this->seriesIdentities[(string) $series] ?? null) === (string) $content;
    }
}
