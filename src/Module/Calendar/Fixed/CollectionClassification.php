<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Fixed;

use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;

/** Shared actor-independent source classification for reads, write-side maintenance and explicit rebuild.
 * @internal
 */
final readonly class CollectionClassification
{
    private const array FIELDS = ['publisher_id', 'kind', 'visibility', 'state', 'moderation_state'];

    public function __construct(private FixedReadQueries $fixedReadQueries) {}

    /** Read the same bounded representative groups, with current source locks for a writer.
     * @return array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}
     */
    public function read(string $parent, bool $current = false): array
    {
        $queries = $this->fixedReadQueries;
        $groups = $queries->representatives($parent, $queries->grouping(), $current);
        $guards = [];
        $direct = $fixed = true;
        $rules = false;
        foreach ($groups as $row) {
            $guards['p' . $row['id']] = self::guard($row);
            $direct = $direct && !(bool) $row['exceptional'];
            $fixed = $fixed && (bool) $row['supported'] && !(bool) $row['overrides'];
            $rules = $rules || (bool) $row['rules'];
        }

        return [
            'ids' => array_map(static fn(array $row): string => (string) $row['id'], $groups),
            'guards' => $guards,
            'direct' => $direct,
            'fixed' => $fixed,
            'rules' => $rules,
            'workRows' => (int) ($groups[0]['total_members'] ?? 0),
            'temporalBounds' => $this->temporalBounds($groups),
        ];
    }

    /** Bind only source grouping fields, never an actor or permission verdict.
     * @param array<string,mixed> $row
     */
    public static function guard(array $row): string
    {
        $fields = array_map(static fn(string $field): string => (string) $row[$field], self::FIELDS);

        return hash('sha256', json_encode($fields, \JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string,mixed>> $groups
     * @return array{native:bool,relative:bool,other:bool,recurrenceDays:?int}
     */
    private function temporalBounds(array $groups): array
    {
        $native = $relative = $other = false;
        $recurrenceDays = null;
        foreach ($groups as $row) {
            $native = $native || (bool) $row['bounds_native'];
            $relative = $relative || (bool) $row['bounds_relative'];
            $other = $other || (bool) $row['bounds_other'];
            if (null !== $row['bounds_recurrence_days']) {
                $recurrenceDays = max($recurrenceDays ?? 0, (int) $row['bounds_recurrence_days']);
            }
        }

        return ['native' => $native, 'relative' => $relative, 'other' => $other, 'recurrenceDays' => $recurrenceDays];
    }

    /** A pure leaf audience edit preserves every time/edge aggregate; update only its two groups.
     * Missing, truncated or ambiguous preimages require the complete classifier.
     *
     * @param array<string,mixed> $before
     * @param array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}} $saved
     *
     * @return array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}|null
     */
    public function visibility(string $root, array $before, string $visibility, array $saved): ?array
    {
        $groups = $this->representativeGroups($before, $saved['ids'], $saved['guards']);
        if (null === $groups) {
            return null;
        }
        $after = $before;
        $after['visibility'] = $visibility;
        $new = self::guard($after);
        if (self::guard($before) === $new) {
            return $saved;
        }
        $groups = $this->moveRepresentative($root, $before, $new, $groups);
        if (\count($groups) >= 501) {
            return null;
        }
        uasort($groups, self::compareIds(...));
        $saved['ids'] = array_values($groups);
        $saved['guards'] = [];
        foreach ($groups as $guard => $id) {
            $saved['guards']['p' . $id] = $guard;
        }

        return $saved;
    }

    /** @param array<string,mixed> $before
     * @param list<string> $ids
     * @param array<string,string> $guards
     *
     * @return array<string,string>|null
     */
    private function representativeGroups(array $before, array $ids, array $guards): ?array
    {
        if ('content' !== $before['kind'] || \count($ids) >= 501) {
            return null;
        }
        $groups = [];
        foreach ($ids as $id) {
            $groups[$guards['p' . $id]] = $id;
        }

        return \count($groups) === \count($ids) && isset($groups[self::guard($before)]) ? $groups : null;
    }

    /** @param array<string,mixed> $before
     * @param array<string,string> $groups
     *
     * @return array<string,string>
     */
    private function moveRepresentative(string $root, array $before, string $new, array $groups): array
    {
        $old = self::guard($before);
        $target = (string) $before['id'];
        if ($groups[$old] === $target) {
            unset($groups[$old]);
            $successor = $this->fixedReadQueries->groupSuccessor($root, $before);
            if (null !== $successor) {
                $groups[$old] = $successor;
            }
        }
        if (!isset($groups[$new]) || self::compareIds($target, $groups[$new]) < 0) {
            $groups[$new] = $target;
        }

        return $groups;
    }

    private static function compareIds(string $left, string $right): int
    {
        return (\strlen($left) <=> \strlen($right)) ?: strcmp($left, $right);
    }
}
