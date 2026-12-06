<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\MainCollectionWorkflow;
use Calendify\Core\Module\Publishing\Membership\MembershipEdits;
use Calendify\Core\Module\Publishing\Membership\MembershipWorkflow;
use Calendify\Core\Module\Publishing\PublicationAccess;

/** Reuse ordinary membership and main-collection policy within one outer graph transaction.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ImportGraphEdges
{
    public function __construct(
        private int $maxMembers,
        private PublicationAccess $publicationAccess,
        private MembershipEdits $membershipEdits,
        private MembershipWorkflow $membershipWorkflow,
        private Persistence\ImportPublicationQueries $importPublicationQueries,
        private MainCollectionWorkflow $mainCollectionWorkflow,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
    ) {}

    /**
     * @param array<string, mixed> $plan
     *
     * @return array{version: string, changed: bool, parents: list<string>, warnings:list<string>}
     */
    public function synchronize(
        AuthenticatedAccount $actor,
        Identity $root,
        string $version,
        array $plan,
        AccountAuthority $account,
    ): array {
        if ('collection' === $plan['kind']) {
            return ['version' => $version, 'changed' => false, 'parents' => [], 'warnings' => []];
        }
        $child = ($this->publicationAccess)->metadata(
            $root,
            true,
            mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
            registered: true,
        )
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $old = $this->old($plan);
        $changedParents = $this->attach($actor, $root, $plan, $old, $account, $child);
        $main = $this->mainCollectionWorkflow->setLocked($account, $child, $version, $plan['main']);
        foreach ($old as $uuid => $row) {
            if (!isset($plan['desired'][$uuid])) {
                $parent = $plan['parents'][$uuid];
                $this->membershipEdits->remove(
                    $actor,
                    Identity::fromString($uuid),
                    Identity::fromBytes((string) $row['public_uuid']),
                    $this->version((string) $parent['id']),
                    $main->version,
                );
                $changedParents[] = $uuid;
            }
        }

        return [
            'version' => $main->version,
            'changed' => [] !== $changedParents || $main->version !== $version,
            'parents' => $changedParents,
            'warnings' => $main->warnings,
        ];
    }

    /**
     * @param array<string, mixed> $plan
     *
     * @return array<string, array<string, mixed>>
     */
    private function old(array $plan): array
    {
        $ids = [];
        foreach ($plan['parents'] as $uuid => $row) {
            $ids[(string) $row['id']] = (string) $uuid;
        }
        $old = [];
        foreach ($plan['old'] as $row) {
            $uuid = $ids[(string) $row['collection_id']];
            if (isset($old[$uuid])) {
                throw new OperationFailed('import.duplicate_placement_requires_resolution');
            }
            $old[$uuid] = $row;
        }

        return $old;
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<string, array<string, mixed>> $old
     * @param array<string,mixed> $child Current locked child
     *
     * @return list<string>
     */
    private function attach(
        AuthenticatedAccount $actor,
        Identity $root,
        array $plan,
        array $old,
        AccountAuthority $account,
        array $child,
    ): array {
        $changed = [];
        foreach ($plan['desired'] as $uuid => $placement) {
            $parent = $plan['parents'][$uuid];
            $id = Identity::fromString($uuid);
            if (!isset($old[$uuid])) {
                $this->membershipWorkflow->attachLocked(
                    $actor->id,
                    $account,
                    $parent,
                    $child,
                    Identity::create(),
                    new MembershipDraft($id, $root, $placement->position),
                    (string) $parent['version'],
                    $this->maxMembers,
                );
                $changed[] = $uuid;
            } elseif ((int) $old[$uuid]['position'] !== $placement->position) {
                $version = $this->version((string) $parent['id']);
                $this->membershipEdits->reposition(
                    $actor,
                    $id,
                    Identity::fromBytes((string) $old[$uuid]['public_uuid']),
                    $version,
                    $placement->position,
                );
                $changed[] = $uuid;
            }
        }

        return $changed;
    }

    private function version(string $internal): string
    {
        return (string) $this->importPublicationQueries->versionOf($internal);
    }
}
