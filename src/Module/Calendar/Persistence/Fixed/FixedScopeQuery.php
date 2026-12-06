<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence\Fixed;

use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

/**
 * SQL scope construction from already authorized internal keys; confers no authority.
 *
 * @internal
 */
final readonly class FixedScopeQuery
{
    /**
     * @param list<string>|null $contents
     * @param list<string>|null $rules
     * @param list<string> $followedRoots
     */
    public function __construct(
        private string $id,
        private ?array $contents,
        private ?array $rules,
        private array $followedRoots,
        private bool $preferTemporalMembership,
        public string $sourcePredicate = '1',
        public bool $useMemberLeadingUtc = false,
    ) {}

    public function explicitSelection(): bool
    {
        return null !== $this->contents && [] === $this->followedRoots;
    }

    /** @return array{string,list<mixed>,list<ParameterType|ArrayParameterType>,string} Predicate, bindings, types, optional source-led member relation. */
    public function iteratorScope(bool $zoned = false, bool $complete = false): array
    {
        if (null === $this->contents) {
            return $this->rootScope($zoned, $complete);
        }
        $members = $this->sourceRelation();
        if ('' !== $members) {
            $parameters = [$this->followedRoots];
            $types = [ArrayParameterType::STRING];
            if ([] !== $this->contents) {
                $parameters[] = $this->contents;
                $types[] = ArrayParameterType::STRING;
            }

            return ['1', $parameters, $types, $members];
        }
        $terms = $parameters = $types = [];
        if ([] !== $this->contents) {
            $terms[] = 'r.content_id IN (?)';
            $parameters[] = $this->contents;
            $types[] = ArrayParameterType::STRING;
        }
        if (null !== $this->rules && [] !== $this->rules) {
            $terms[] = 'r.rule_id IN (?)';
            $parameters[] = $this->rules;
            $types[] = ArrayParameterType::STRING;
        }
        if ([] !== $this->followedRoots) {
            // Eligibility is checked for the bounded, currently authorized candidates in readable().
            // Repeating that proof over every followed membership before the temporal range is wasteful.
            $terms[] = ('EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_ITEM . ' item WHERE item.collection_id IN (?) AND item.child_id=r.content_id
                AND item.offset_days IS NULL AND item.offset_seconds IS NULL)');
            $parameters[] = $this->followedRoots;
            $types[] = ArrayParameterType::STRING;
        }

        return [[] === $terms ? '0' : '(' . implode(' OR ', $terms) . ')', $parameters, $types, ''];
    }

    /** @return array{string,list<mixed>,list<ParameterType>,string} */
    public function rootScope(bool $zoned, bool $complete = false): array
    {
        if (($zoned || $complete) && $this->useMemberLeadingUtc) {
            // The collection bounds complete DATE and selected UTC lookups before ordering. Distinct children
            // keep a single result per rule.
            return [
                '1',
                [$this->id],
                [ParameterType::STRING],
                '(SELECT DISTINCT child_id FROM ' . Tables::COLLECTION_ITEM . ' FORCE INDEX (ix_membership_scope_child)
                WHERE collection_id=? AND offset_days IS NULL AND offset_seconds IS NULL)',
            ];
        }
        $membership = ('SELECT 1 FROM ' . Tables::COLLECTION_ITEM
            . ' item WHERE item.collection_id=? AND item.child_id=r.content_id AND item.offset_days IS NULL AND item.offset_seconds IS NULL');
        $scope = $zoned && $this->preferTemporalMembership
            ? '(' . $membership . ' LIMIT 1)=1'
            : 'EXISTS(' . $membership . ')';

        return [$scope, [$this->id], [ParameterType::STRING], ''];
    }

    private function sourceRelation(): string
    {
        if (null === $this->contents || [] !== ($this->rules ?? []) || [] === $this->followedRoots) {
            return '';
        }

        // Whole-publication selections and followed memberships form one deduplicated
        // source relation before rule ranking. Exact-rule selections retain their scope.
        $direct = [] === $this->contents
            ? ''
            : (' UNION SELECT id child_id FROM ' . Tables::PUBLICATION . ' WHERE id IN (?)');
        $distinct = '' === $direct ? 'DISTINCT ' : '';

        return '(SELECT ' . $distinct . ('child_id FROM ' . Tables::COLLECTION_ITEM . ' FORCE INDEX (ix_membership_scope_child)
            WHERE collection_id IN (?) AND offset_days IS NULL AND offset_seconds IS NULL') . $direct . ')';
    }
}
