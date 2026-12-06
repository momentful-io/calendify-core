<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** Explicit roots and surviving resources whose authored references may be changed. */
final readonly class DeletionPlan
{
    /** @var array<string, string> */
    public array $targets;
    /** @var array<string, string> Surviving collections losing memberships */
    public array $parents;
    /** @var array<string, string> Surviving contents whose Main is cleared */
    public array $clearMain;

    /**
     * @param array<string, mixed> $targets
     * @param array<string, mixed> $parents
     * @param array<string, mixed> $clearMain
     */
    public function __construct(array $targets, array $parents = [], array $clearMain = [])
    {
        if ([] === $targets || \count($targets) > 1000) {
            throw new InvalidInput('deletion.plan_too_large_or_empty');
        }
        if ([] !== array_intersect_key($targets, $parents + $clearMain)
            || [] !== array_intersect_key(
                $parents,
                $clearMain,
            )) {
            throw new InvalidInput('deletion.conflicting_plan');
        }
        $this->targets = $this->validated($targets);
        $this->parents = $this->validated($parents);
        $this->clearMain = $this->validated($clearMain);
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array<string, string>
     */
    private function validated(array $map): array
    {
        $validated = [];
        foreach ($map as $id => $version) {
            Identity::fromString((string) $id);
            if (!\is_string($version) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $version)) {
                throw new InvalidInput('deletion.invalid_version');
            }
            $validated[$id] = $version;
        }
        ksort($validated, SORT_STRING);

        return $validated;
    }

    /** @return list<Identity> */
    public function resources(): array
    {
        $ids = array_keys($this->targets + $this->parents + $this->clearMain);
        sort($ids, SORT_STRING);

        return array_map(Identity::fromString(...), $ids);
    }
}
