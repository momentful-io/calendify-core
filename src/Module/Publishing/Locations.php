<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Api\Publishing\Dto\LocationPage;
use Calendify\Core\Api\Publishing\LocationApiInterface;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Publishing\Persistence\LocationQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Psr\Clock\ClockInterface;

/** Current publisher catalogue authority, independent of a publication's read/edit permissions.
 * Concrete transaction, typed domain/DTO, authority, audit and SQL dependencies share one operation boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Locations implements LocationApiInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TypeRegistry $types,
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private PublisherQueries $publisherQueries,
        private ActionAccess $actionAccess,
        private LocationQueries $locationQueries,
        private StorageKeys $storageKeys,
        private OperationLog $operationLog,
    ) {}

    public function create(
        AuthenticatedAccount $actor,
        Identity $publisher,
        LocationDetails $details,
        ?Identity $identity = null,
    ): Location {
        return $this->createMany($actor, $publisher, [(string) ($identity ?? Identity::create()) => $details])[0];
    }

    /** @param array<array-key,mixed> $locations
     * @return list<Location>
     */
    public function createMany(AuthenticatedAccount $actor, Identity $publisher, array $locations): array
    {
        $entries = $this->creations($locations);

        return $this->transactionManager->run(function () use ($actor, $publisher, $entries): array {
            $account = $this->publicationAccess->actor($actor, true);
            $internal = $this->publisherQueries->key($publisher) ?? throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
            $this->actionAccess->require($account, CoreAction::LocationManage->value, $internal);
            $queries = $this->locationQueries;
            $identities = array_map(Identity::fromString(...), array_keys($entries));
            $existing = $queries->existingPublishers($identities);
            if ([] !== array_diff($existing, [$internal])) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            if ([] !== $existing) {
                throw new OperationFailed('write.request_conflict');
            }
            $queries->insertMany($internal, $entries);
            $created = $queries->many($identities);
            $result = [];
            foreach ($identities as $identity) {
                $item = $created[(string) $identity] ?? throw new OperationFailed(
                    'location.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
                $this->audit('location.create', $account, $item->id);
                $result[] = $item;
            }

            return $result;
        });
    }

    /** @param array<array-key,mixed> $entries
     * @return array<string,LocationDetails>
     */
    private function creations(array $entries): array
    {
        if ([] === $entries || \count($entries) > 500) {
            throw new InvalidInput('location.invalid_batch');
        }
        $result = [];
        foreach ($entries as $key => $details) {
            if (!\is_string($key) || !$details instanceof LocationDetails) {
                throw new InvalidInput('location.invalid_batch');
            }
            $identity = (string) Identity::fromString($key);
            if (isset($result[$identity])) {
                throw new InvalidInput('location.invalid_batch');
            }
            $result[$identity] = $details;
        }

        return $result;
    }

    private function audit(string $action, AccountAuthority $account, Identity $id, ?string $version = null): void
    {
        $this->operationLog->record($action, 'success', $this->clock->now(), $account, $id, null, $version);
    }

    public function get(AuthenticatedAccount $actor, Identity $id): Location
    {
        return $this->transactionManager->read(function () use ($actor, $id): Location {
            [$row] = $this->context($actor, $id, false);

            return $this->locationQueries->inserted((string) $row['id']);
        });
    }

    /** @return array{array<string,mixed>,AccountAuthority} */
    private function context(AuthenticatedAccount $actor, Identity $id, bool $write, ?string $version = null): array
    {
        $account = $this->publicationAccess->actor($actor, $write);
        $queries = $this->locationQueries;
        $row = $queries->metadata($id, $write)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $actions = $this->actionAccess;
        if ($write || !$actions->allows($account, CoreAction::LocationManage->value, (string) $row['publisher_id'])) {
            $actions->require($account, $write ? CoreAction::LocationManage->value : CoreAction::LocationUse->value, (string) $row['publisher_id']);
        }
        if ($write && (string) $row['version'] !== $version) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        if ($write) {
            $this->requireSupportedReferences();
        }

        return [$row, $account];
    }

    private function requireSupportedReferences(): void
    {
        if ($this->locationQueries->hasUnmanagedReferences()) {
            throw new OperationFailed('location.references_require_resolution');
        }
    }

    public function catalogue(
        AuthenticatedAccount $actor,
        Identity $publisher,
        ?Identity $after = null,
        int $limit = 25,
    ): LocationPage {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('location.invalid_page_size');
        }

        return $this->transactionManager->read(function () use ($actor, $publisher, $after, $limit): LocationPage {
            $account = $this->publicationAccess->actor($actor);
            $internal = $this->publisherQueries->key($publisher) ?? throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
            $actions = $this->actionAccess;
            $manage = $actions->allows($account, CoreAction::LocationManage->value, $internal);
            if (!$manage) {
                $actions->require($account, CoreAction::LocationUse->value, $internal);
            }

            return $this->page($publisher, $internal, $after, $limit, $manage);
        });
    }

    private function page(
        Identity $publisher,
        string $internal,
        ?Identity $after,
        int $limit,
        bool $manage,
    ): LocationPage {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('location.invalid_page_size');
        }
        $items = $this->locationQueries->page($internal, $after, $limit + 1);
        $more = \count($items) > $limit;
        if ($more) {
            array_pop($items);
        }

        return new LocationPage($publisher, $items, $more ? $items[array_key_last($items)]->id : null, $manage);
    }

    public function forPublication(
        AuthenticatedAccount $actor,
        Identity $publication,
        ?Identity $after = null,
        int $limit = 25,
        bool $rooms = false,
        ?string $resource = null,
    ): LocationPage {
        return $this->transactionManager->read(
            function () use ($actor, $publication, $after, $limit, $rooms, $resource): LocationPage {
                $access = $this->publicationAccess;
                $account = $access->actor($actor);
                $row = $access->metadata($publication)
                    ?: throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                if (!PublicationAccess::matchesResource($row, $resource)) {
                    throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                }
                $type = $this->types->definition((string) $row['type_key']);
                $access->requireAction($account, $row, $type->manageAction);
                $action = $rooms ? $type->roomAction : $type->locationAction;
                if (($rooms ? 'collection' : 'content') !== $row['kind'] || null === $action) {
                    throw new OperationFailed('publication.location_not_supported');
                }
                $access->requireAction($account, $row, $action);
                $this->actionAccess->require($account, CoreAction::LocationUse->value, (string) $row['publisher_id']);
                $publisher = $this->storageKeys->uuid(IdentityTable::Account, (string) $row['publisher_id'])
                    ?? throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );

                return $this->page(
                    $publisher,
                    (string) $row['publisher_id'],
                    $after,
                    $limit,
                    $this->actionAccess->allows($account, CoreAction::LocationManage->value, (string) $row['publisher_id']),
                );
            },
        );
    }

    public function editing(AuthenticatedAccount $actor, Identity $id): Location
    {
        return $this->transactionManager->read(function () use ($actor, $id): Location {
            [$row, $account] = $this->context($actor, $id, false);
            $this->actionAccess->require($account, CoreAction::LocationManage->value, (string) $row['publisher_id']);
            $queries = $this->locationQueries;
            $this->requireSupportedReferences();

            return $queries->inserted((string) $row['id']);
        });
    }

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        LocationDetails $patch,
    ): Location {
        return $this->transactionManager->run(function () use ($actor, $id, $expectedVersion, $patch): Location {
            [$row, $account] = $this->context($actor, $id, true, $expectedVersion);
            $queries = $this->locationQueries;
            $current = $queries->inserted((string) $row['id']);
            if ($current->details == $patch) {
                return $current;
            }
            $queries->replace((string) $row['id'], $patch);
            $result = $queries->inserted((string) $row['id']);
            $this->audit('location.update', $account, $id, $result->version);

            return $result;
        });
    }

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void
    {
        $this->transactionManager->run(function () use ($actor, $id, $expectedVersion): void {
            [$row, $account] = $this->context($actor, $id, true, $expectedVersion);
            $queries = $this->locationQueries;
            $queries->inserted((string) $row['id']);
            if ($queries->inUse((string) $row['id'])) {
                throw new OperationFailed('location.in_use');
            }
            $queries->remove((string) $row['id']);
            $this->audit('location.delete', $account, $id);
        });
    }
}
