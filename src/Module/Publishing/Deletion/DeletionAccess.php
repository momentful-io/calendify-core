<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Deletion;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;

/**
 * @internal
 */
final readonly class DeletionAccess
{
    public function __construct(
        private TypeRegistry $types,
        private OperationAvailability $operationAvailability,
        private PublicationAccess $publicationAccess,
        private ?PublicationKind $expectedKind = null,
    ) {}

    /** @param array<string,array<string,mixed>> $locked Roots already locked in this same transaction
     * @return array<string, array<string, mixed>>
     */
    public function resources(
        AccountAuthority $actor,
        DeletionPlan $plan,
        array $locked = [],
        bool $write = true,
    ): array {
        $rows = [];
        $access = $this->publicationAccess;
        foreach ($plan->resources() as $id) {
            $rows[(string) $id] = $locked[(string) $id] ?? ($access->metadata(
                $id,
                $write,
                mainConsistency: true,
                registered: true,
            )
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                ));
        }
        foreach ($plan->targets as $id => $version) {
            if (null !== $this->expectedKind && $rows[$id]['kind'] !== $this->expectedKind->value) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $access->requireAction($actor, $rows[$id], CoreAction::PublicationDelete->value);
            $this->availability($rows[$id]);
            $access->requireVersion($rows[$id], $version);
        }
        $this->related($actor, $plan->parents, $rows, 'collection');
        $this->related($actor, $plan->clearMain, $rows, 'content');

        return $rows;
    }

    /** Generic explicit deletion uses stored kind/context when its provider is absent.
     * Installed providers retain their action restriction; absent providers cannot bypass
     * the installation's independent global collection-management restriction.
     *
     * @param array<string,mixed> $row
     */
    private function availability(array $row): void
    {
        $key = (string) $row['type_key'];
        if (null !== $this->types->find($key)) {
            $this->operationAvailability->require($this->types->definition($key)->manageAction);

            return;
        }
        if ('collection' === $row['kind'] && null === $row['context_content_id']
            && false === $this->operationAvailability->configured()->globalCollectionManagement) {
            throw new OperationFailed(
                'capability.unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    /**
     * @param array<string, string> $versions
     * @param array<string, array<string, mixed>> $rows
     */
    private function related(AccountAuthority $actor, array $versions, array $rows, string $kind): void
    {
        foreach ($versions as $id => $version) {
            $row = $rows[$id];
            if ($row['kind'] !== $kind) {
                throw new OperationFailed('deletion.reference_plan_mismatch');
            }
            $action = $this->types->definition((string) $row['type_key'])->manageAction;
            $this->publicationAccess->requireAction($actor, $row, $action);
            $this->publicationAccess->requireVersion($row, $version);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return list<string>
     */
    public function targets(DeletionPlan $plan, array $rows): array
    {
        return array_map(static fn(string $id): string => (string) $rows[$id]['id'], array_keys($plan->targets));
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     */
    public function topology(DeletionPlan $plan, array $rows): bool
    {
        foreach (array_keys($plan->targets) as $id) {
            if ('collection' === $rows[$id]['kind'] || null !== $rows[$id]['canonical_schedule_id']) {
                return true;
            }
        }

        return false;
    }
}
