<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Psr\Clock\ClockInterface;

/** One locked aggregate update: authorize, apply ordered field families, validate, version and audit. @internal
 * This locked aggregate coordinator preserves ordered field, inheritance, audience and temporal edits; field implementations are separate.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PublicationEdits
{
    public function __construct(
        private PublicationTimeChanges $timeChanges,
        private PublicationFields $fields,
        private ClockInterface $clock,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private PublicationChangeMaintenance $classificationMaintenance,
        private Persistence\PublicationQueries $publicationQueries,
        private Persistence\LocationQueries $locationQueries,
        private Persistence\ScheduleRoomQueries $scheduleRoomQueries,
        private OperationLog $operationLog,
        private OperationAvailability $operationAvailability,
        private PublicationValidation $publicationValidation,
        private VisibilityInheritanceWorkflow $visibilityInheritanceWorkflow,
        private MainCollectionWorkflow $mainCollectionWorkflow,
        private ?PublicationKind $expectedKind = null,
    ) {}

    /** Authorized edit metadata only; this operation never hydrates private text or payloads. */
    public function currentVersion(
        AuthenticatedAccount $actor,
        Identity $id,
        bool $collectionRequired = false,
    ): PublicationRevision {
        return $this->transactionManager->read(function () use ($actor, $id, $collectionRequired): PublicationRevision {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $row = $access->metadata($id, mainConsistency: true, registered: true);
            if (false === $row || (null !== $this->expectedKind && $row['kind'] !== $this->expectedKind->value)) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $type = $this->publicationAccess->managementType($this->types, $account, $row);
            $access->requireAction($account, $row, $type->manageAction);
            if ($collectionRequired && 'collection' !== $row['kind']) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }

            return new PublicationRevision($id, (string) $row['version']);
        });
    }

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        EntryPatch|CollectionPatch $patch,
    ): PublicationRevision {
        return $this->transactionManager->run(
            function () use ($actor, $id, $expectedVersion, $patch): PublicationRevision {
                try {
                    $sourceChanges = [] !== array_intersect(
                        array_keys($patch->values()),
                        [
                            'payload',
                            'details',
                            'mainCollection',
                            'inheritanceMode',
                            'propagateVisibility',
                            'visibility',
                            'state',
                            'time',
                        ],
                    );
                    [$row, $account] = $this->context($actor, $id, $expectedVersion, $sourceChanges);
                } catch (AuthorizationDenied $failure) {
                    throw $failure->forFields(array_keys($patch->values()));
                }
                if ([] === $patch->values()) {
                    return new PublicationRevision($id, (string) $row['version']);
                }
                $readable = $this->publicationAccess->readable($row, $account);
                [$changed, $warnings, $locale] = $this->applyPatch($actor, $row, $account, $patch, $readable);
                if (!$changed && $readable) {
                    return new PublicationRevision($id, (string) $row['version']);
                }

                // A blind manager must not learn whether a guessed private value was equal.
                // Domain values still avoid redundant writes; the command acknowledgement stays opaque.
                return $this->finish($row, $account, $id, 'publication.update', $warnings, $locale);
            },
        );
    }

    /** @return array{array<string, mixed>, AccountAuthority} */
    private function context(
        AuthenticatedAccount $actor,
        Identity $id,
        string $version,
        bool $sourceChanges = false,
    ): array {
        [$row, $account] = $this->publicationAccess->lock(
            $actor,
            $id,
            serializeActor: false,
            sourceChanges: $sourceChanges,
        );
        if (null !== $this->expectedKind && $row['kind'] !== $this->expectedKind->value) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $type = $this->publicationAccess->managementType($this->types, $account, $row);
        $this->publicationAccess->requireAction($account, $row, $type->manageAction);
        $this->publicationAccess->requireVersion($row, $version);

        return [$row, $account];
    }

    /** @param array<string,mixed> $row Current write-locked metadata
     * @return array{bool,list<string>,?string}
     */
    private function applyPatch(
        AuthenticatedAccount $actor,
        array $row,
        AccountAuthority $account,
        EntryPatch|CollectionPatch $patch,
        bool $readable,
    ): array {
        $changes = $patch->values();
        $text = array_intersect_key($changes, array_flip(['title', 'summary', 'body']));
        $changed = $this->fields->apply($row, $account, $changes, $patch->locale);
        $mainChanged = $this->fieldChange(
            $changes,
            ['mainCollection'],
            fn() => $this->patchMain($row, $account, $changes),
        );
        $inheritanceChanged = $this->patchInheritance($row, $changes);
        $changed = in_array(true, [$mainChanged, $inheritanceChanged, $changed], true);
        [$audienceChanged, $warnings] = $this->fieldChange(
            $changes,
            ['visibility', 'state'],
            fn() => $this->patchAudience($row, $account, $changes, $readable, ['visibility'] === array_keys($changes)),
        );
        $changed = $audienceChanged || $changed;
        [$timeOrRelationsChanged, $relationWarnings] = $this->fieldChange(
            $changes,
            ['time', 'timeSeries', 'relations'],
            fn() => $this->timeChanges->apply($actor, $row, $account, $patch, $readable, $changed),
        );
        $changed = $timeOrRelationsChanged || $changed;
        $warnings = [...$warnings, ...$relationWarnings];
        if (in_array(true, [$mainChanged, $inheritanceChanged, $audienceChanged], true)) {
            $warnings = [
                ...$warnings,
                ...$this->visibilityInheritanceWorkflow->reconcile((string) $row['id'], $account, $this->clock->now()),
            ];
        }

        return [$changed, $warnings, [] === $text ? null : $patch->locale];
    }

    /** @template T
     * @param array<string,mixed> $changes
     * @param list<string> $fields
     * @param callable():T $operation
     *
     * @return T
     */
    private function fieldChange(array $changes, array $fields, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (AuthorizationDenied $failure) {
            throw $failure->forFields(array_values(array_intersect($fields, array_keys($changes))));
        }
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $changes
     */
    private function patchMain(array $row, AccountAuthority $account, array $changes): bool
    {
        if (!array_key_exists('mainCollection', $changes)) {
            return false;
        }
        $this->operationAvailability->require('collection.main');
        [$changed] = $this->mainCollectionWorkflow->replace(
            $account,
            $row,
            $changes['mainCollection'],
            reconcile: false,
        );
        if ($changed) {
            $this->classificationMaintenance->invalidate([(string) $row['id']]);
        }

        return $changed;
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $changes
     */
    private function patchInheritance(array $row, array $changes): bool
    {
        if (!array_key_exists('inheritanceMode', $changes) && !array_key_exists('propagateVisibility', $changes)) {
            return false;
        }
        $mode = $changes['inheritanceMode'] ?? (string) $row['visibility_inheritance'];
        $propagate = $changes['propagateVisibility'] ?? (bool) $row['propagate_visibility'];
        if ($propagate && 'collection' !== $row['kind']) {
            throw new InvalidInput('publication.collection_required');
        }
        if ($mode === $row['visibility_inheritance'] && $propagate === (bool) $row['propagate_visibility']) {
            return false;
        }
        $this->publicationQueries->inheritance((string) $row['id'], $mode, $propagate);
        $this->classificationMaintenance->invalidate([(string) $row['id']]);

        return true;
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $changes
     *
     * @return array{bool,list<string>}
     */
    private function patchAudience(
        array $row,
        AccountAuthority $account,
        array $changes,
        bool $readable,
        bool $visibilityOnly,
    ): array {
        $queries = $this->publicationQueries;
        $warnings = [];
        if (!isset($changes['visibility']) && !isset($changes['state'])) {
            return [false, []];
        }
        $visibility = $changes['visibility'] ?? (string) $row['visibility'];
        $state = $changes['state'] ?? (string) $row['state'];
        $different = $visibility !== $row['visibility'] || $state !== $row['state'];
        if ('published' === $state && ($different || !$readable)) {
            $this->publicationAccess->requireAction(
                $account,
                $row,
                $this->types->definition((string) $row['type_key'])->publishAction,
            );
        }
        if ($different) {
            $saved = $visibilityOnly ? ($this->classificationMaintenance)->captureVisibility($row) : [];
            $queries->audience((string) $row['id'], $visibility, $state);
            $this->classificationMaintenance->invalidate([(string) $row['id']]);
            $this->classificationMaintenance->retainVisibility($row, $visibility, $saved);
        }

        return [$different, $warnings];
    }

    /** @param array<string, mixed> $row
     * @param list<string> $warnings
     */
    private function finish(
        array $row,
        AccountAuthority $account,
        Identity $id,
        string $action,
        array $warnings = [],
        ?string $locale = null,
    ): PublicationRevision {
        $this->publicationValidation->current($id, $account->id, $locale);
        $this->publicationQueries->advance((string) $row['id'], $this->clock->now());
        if (\in_array(
            $action,
            [
                'publication.audience',
                'publication.content_details',
                'publication.visibility_policy',
                'publication.type_data',
            ],
            true,
        )) {
            $this->classificationMaintenance->invalidate([(string) $row['id']]);
        }
        $version = $this->publicationQueries->version((string) $row['id']);
        $this->operationLog->record(
            $action,
            'success',
            $this->clock->now(),
            $account,
            $id,
            reason: \in_array(
                'visibility.inheritance_skipped',
                $warnings,
                true,
            ) ? 'visibility.inheritance_skipped' : null,
            resourceVersion: $version,
        );

        return new PublicationRevision($id, $version, $warnings);
    }

    public function setRoom(
        AuthenticatedAccount $actor,
        Identity $id,
        string $version,
        Identity $location,
        ?string $liveStreamUrl = null,
        bool $remove = false,
    ): PublicationRevision {
        if (null !== $liveStreamUrl) {
            new PublicationWebsite($liveStreamUrl);
        }
        if ($remove && null !== $liveStreamUrl) {
            throw new InvalidInput('schedule.ambiguous_room');
        }

        return $this->transactionManager->run(
            function () use ($actor, $id, $version, $location, $liveStreamUrl, $remove): PublicationRevision {
                [$row, $account] = $this->context($actor, $id, $version);
                $type = $this->types->definition((string) $row['type_key']);
                if ('collection' !== $row['kind'] || null === $type->roomAction) {
                    throw new OperationFailed('publication.rooms_not_supported');
                }
                $access = $this->actionAccess;
                $access->require($account, $type->roomAction, (string) $row['publisher_id'], (string) $row['id']);
                if (!$remove) {
                    $access->require($account, CoreAction::LocationUse->value, (string) $row['publisher_id']);
                }
                $locations = $this->locationQueries;
                $place = $locations->metadata($location)
                    ?: throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                if ((string) $place['publisher_id'] !== (string) $row['publisher_id']) {
                    throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                }
                $locations->inserted((string) $place['id']);
                $this->scheduleRoomQueries->set((string) $row['id'], (string) $place['id'], $liveStreamUrl, $remove);

                return $this->finish($row, $account, $id, 'publication.room');
            },
        );
    }
}
