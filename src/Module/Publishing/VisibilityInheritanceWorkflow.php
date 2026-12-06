<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LogicException;

/** Synchronous supported-write maintenance, never a read-time authority hierarchy.
 * @internal
 */
final readonly class VisibilityInheritanceWorkflow
{
    public function __construct(
        private Connection $connection,
        private TypeRegistry $types,
        private InheritanceScope $scope,
        private OperationLog $operationLog,
        private Persistence\PublicationQueries $publicationQueries,
        private PublicationChangeMaintenance $classificationMaintenance,
        private ActionAccess $actionAccess,
    ) {}

    /** The caller owns the root's final version/audit. Descendant changes are audited individually.
     * @return list<string> opaque warning codes; never child identifiers, titles or counts
     */
    public function reconcile(string $id, AccountAuthority $actor, DateTimeImmutable $now): array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('visibility.transaction_required');
        }
        [$root, $warnings] = $this->fromMain($this->row($id), $actor);

        return array_keys($warnings + $this->descendants($root, $actor, $now));
    }

    /** @param array<string,mixed> $root
     * @return array{array<string,mixed>,array<string,true>}
     */
    private function fromMain(array $root, AccountAuthority $actor): array
    {
        if (null === $root['main_collection_id']) {
            return [$root, []];
        }
        $parent = $this->row((string) $root['main_collection_id']);
        if (!$this->requested($root, $parent)) {
            return [$root, []];
        }
        if (!$this->permitted($root, $parent, $actor)) {
            return [$root, ['visibility.inheritance_skipped' => true]];
        }
        $changed = $this->copy($root, $parent);
        $root['visibility'] = $parent['visibility'];

        return [$root, $changed ? ['visibility.inherited' => true] : []];
    }

    /** @return array<string,mixed> */
    private function row(string $id): array
    {
        return ($this->publicationQueries)->lockInheritancePublication($id)
            ?: throw new OperationFailed(
                'resource.not_found', failureKind: FailureKind::NotFound, failureCode: 'resource.not_found',
            );
    }

    /** @param array<string,mixed> $child
     * @param array<string,mixed> $parent
     */
    private function requested(array $child, array $parent): bool
    {
        return 'locked' !== $child['visibility_inheritance']
            && ((bool) $parent['propagate_visibility']
                || 'follow_main' === $child['visibility_inheritance']);
    }

    /** @param array<string,mixed> $child
     * @param array<string,mixed> $parent
     */
    private function permitted(array $child, array $parent, AccountAuthority $actor): bool
    {
        return isset($this->permittedBatch([$child], $parent, $actor)[(string) $child['id']]);
    }

    /** One authority intersection for both a root and descendant batches; current role facts stay locked.
     * @param list<array<string,mixed>> $children
     * @param array<string,mixed> $parent
     *
     * @return array<string,true>
     */
    private function permittedBatch(array $children, array $parent, AccountAuthority $actor): array
    {
        $parentType = $this->types->find((string) $parent['type_key']);
        $access = $this->actionAccess;
        if (null === $parentType
            || (InheritanceScope::AuthorizedBoth === $this->scope
                && !$access->allows(
                    $actor,
                    $parentType->describe()->manageAction,
                    (string) $parent['publisher_id'],
                    (string) $parent['id'],
                ))) {
            return [];
        }
        [$required, $byAction] = $this->requirements($children, $parent);
        $facts = [];
        foreach ($byAction as $action => $targets) {
            $facts[$action] = $access->allowedPublications($actor, $action, $targets);
        }
        $permitted = [];
        foreach ($required as $id => $actions) {
            if (!$this->allAllowed((string) $id, $actions, $facts)) {
                continue;
            }
            $permitted[(string) $id] = true;
        }

        return $permitted;
    }

    /** @param list<array<string,mixed>> $children
     * @param array<string,mixed> $parent
     *
     * @return array{array<string,list<string>>,array<string,list<array<string,mixed>>>}
     */
    private function requirements(array $children, array $parent): array
    {
        $required = [];
        $byAction = [];
        foreach ($children as $child) {
            $type = $this->types->find((string) $child['type_key']);
            if (null === $type
                || (InheritanceScope::SamePublisher === $this->scope
                    && (string) $child['publisher_id'] !== (string) $parent['publisher_id'])) {
                continue;
            }
            $descriptor = $type->describe();
            $actions = 'published' === $child['state'] ? [$descriptor->manageAction, $descriptor->publishAction]
                : [$descriptor->manageAction];
            $required[(string) $child['id']] = array_values(array_unique($actions));
            foreach (array_unique($actions) as $action) {
                $byAction[$action][] = $child;
            }
        }

        return [$required, $byAction];
    }

    /** @param list<string> $actions
     * @param array<string,array<string,true>> $facts
     */
    private function allAllowed(string $id, array $actions, array $facts): bool
    {
        foreach ($actions as $action) {
            if (!isset($facts[$action][$id])) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $child
     * @param array<string,mixed> $parent
     */
    private function copy(array $child, array $parent): bool
    {
        if ($child['visibility'] === $parent['visibility']) {
            return false;
        }
        $this->publicationQueries->copyAudience((string) $parent['visibility'], (string) $child['id']);
        $this->classificationMaintenance->invalidate([(string) $child['id']]);

        return true;
    }

    /** @param array<string,mixed> $root
     * @return array<string,true>
     */
    private function descendants(array $root, AccountAuthority $actor, DateTimeImmutable $now): array
    {
        $warnings = [];
        $pending = [$root];
        $seen = [];
        while ([] !== $pending) {
            $parent = array_pop($pending);
            if ('collection' !== $parent['kind']) {
                continue;
            }
            $key = 'p' . $parent['id'];
            if (isset($seen[$key])) {
                throw new OperationFailed('membership.cycle');
            }
            $seen[$key] = true;
            $after = '0';
            do {
                $children = $this->publicationQueries->inheritingChildren($parent, $after);
                [$collections, $skipped] = $this->inheritBatch($children, $parent, $actor, $now);
                array_push($pending, ...$collections);
                if ($skipped) {
                    $warnings['visibility.inheritance_skipped'] = true;
                }
                $after = (string) ($children[array_key_last($children) ?? 0]['id'] ?? $after);
            } while (100 === \count($children));
        }

        return $warnings;
    }

    /** @param list<array<string,mixed>> $children
     * @param array<string,mixed> $parent
     *
     * @return array{list<array<string,mixed>>,bool}
     */
    private function inheritBatch(
        array $children,
        array $parent,
        AccountAuthority $actor,
        DateTimeImmutable $now,
    ): array {
        $permitted = $this->permittedBatch($children, $parent, $actor);
        $changed = [];
        $collections = [];
        $skipped = false;
        foreach ($children as $child) {
            $id = (string) $child['id'];
            if (!isset($permitted[$id])) {
                $skipped = true;
                continue;
            }
            if ($child['visibility'] !== $parent['visibility']) {
                $changed[] = $id;
            }
            $child['visibility'] = $parent['visibility'];
            if ('collection' === $child['kind']) {
                $collections[] = $child;
            }
        }
        if ([] !== $changed) {
            $current = $this->publicationQueries->copyAudiences($changed, (string) $parent['visibility'], $now);
            $this->classificationMaintenance->invalidate($changed);
            $this->operationLog->inheritedPublications($current, $now, $actor);
        }

        return [$collections, $skipped];
    }
}
