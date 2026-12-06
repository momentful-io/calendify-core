<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\Person;
use Calendify\Core\Api\Publishing\Dto\PersonPage;
use Calendify\Core\Api\Publishing\Dto\PersonProfile;
use Calendify\Core\Api\Publishing\PeopleApiInterface;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Publishing\Persistence\ContentPersonQueries;
use Calendify\Core\Module\Publishing\Persistence\PersonQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Psr\Clock\ClockInterface;

/** Publisher catalogue authority is independent of publication management/read and account data.
 * Typed DTO/domain/transaction/authority/audit/SQL dependencies are explicit at this operation boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class People implements PeopleApiInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TypeRegistry $types,
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private PersonQueries $personQueries,
        private ContentPersonQueries $contentPersonQueries,
        private PublicationQueries $publicationQueries,
        private PublisherQueries $publisherQueries,
        private ActionAccess $actionAccess,
        private PublicationPeople $publicationPeople,
        private StorageKeys $storageKeys,
        private OperationLog $operationLog,
        private RoleGrants $roleGrants,
        private bool $mainConsistency = true,
    ) {}

    public function profile(
        ?AuthenticatedAccount $actor,
        Identity $id,
        ?Identity $after = null,
        int $limit = 25,
        string $locale = 'en',
    ): PersonProfile {
        $this->validateProfileQuery($limit, $locale);

        return $this->transactionManager->read(function () use ($actor, $id, $after, $limit, $locale): PersonProfile {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $queries = $this->personQueries;
            $person = $queries->metadata($id)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
            $rows = $this->profileEntries($person, $after, $limit, $account, $access, $scope);
            // A later empty page must still prove that this person has a current readable use.
            if ([] === $rows
                && (null === $after
                    || [] === $this->profileEntries(
                        $person,
                        null,
                        1,
                        $account,
                        $access,
                        $scope,
                    ))) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $more = \count($rows) > $limit;
            $rows = \array_slice($rows, 0, $limit);
            $entries = PublicationContextReader::links(
                rows: $rows,
                locale: $locale,
                publicationQueries: $this->publicationQueries,
            );
            $details = $queries->get((string) $person['id'])->details;

            $last = end($entries);

            return new PersonProfile($id, $details, $entries, $more && false !== $last ? $last->id : null);
        });
    }

    private function validateProfileQuery(int $limit, string $locale): void
    {
        if ($limit < 1 || $limit > 100 || \strlen($locale) > 35
            || !preg_match(
                '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/',
                $locale,
            )) {
            throw new InvalidInput('person.invalid_profile_query');
        }
    }

    /** @param array<string,mixed> $person
     * @return list<array<string,mixed>> Current admitted metadata only, at most limit+1
     */
    private function profileEntries(
        array $person,
        ?Identity $after,
        int $limit,
        ?AccountAuthority $account,
        PublicationAccess $access,
        PublicationReadScope $scope,
    ): array {
        $assignments = $this->contentPersonQueries;
        $publications = $this->publicationQueries;
        $visible = [];
        do {
            $keys = $assignments->forPerson((string) $person['id'], (string) $person['publisher_id'], $after);
            $metadata = $publications->readMetadata(
                array_values(array_unique($keys)),
                $this->mainConsistency,
                null !== $account,
            );
            foreach ($access->readableBatch($metadata, $account, $scope) as $row) {
                $visible[] = $row;
                if (\count($visible) > $limit) {
                    return $visible;
                }
            }
            $last = end($keys);
            $after = false === $last ? $after : Identity::fromBytes($last);
        } while (100 === \count($keys));

        return $visible;
    }

    public function get(AuthenticatedAccount $actor, Identity $id): Person
    {
        return $this->transactionManager->read(function () use ($actor, $id): Person {
            [$row] = $this->context($actor, $id, false);

            return $this->personQueries->get((string) $row['id']);
        });
    }

    /** @return array{array<string,mixed>,AccountAuthority} */
    private function context(AuthenticatedAccount $actor, Identity $id, bool $write, ?string $version = null): array
    {
        $account = $this->publicationAccess->actor($actor, $write);
        $row = ($this->personQueries)->metadata($id, $write)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $actions = $this->actionAccess;
        if ($write || !$actions->allows($account, CoreAction::PersonManage->value, (string) $row['publisher_id'])) {
            $actions->require($account, $write ? CoreAction::PersonManage->value : CoreAction::PersonUse->value, (string) $row['publisher_id']);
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
        if ($this->personQueries->hasUnmanagedReferences()) {
            throw new OperationFailed('person.references_require_resolution');
        }
    }

    public function create(
        AuthenticatedAccount $actor,
        Identity $publisher,
        PersonDetails $details,
        ?Identity $identity = null,
    ): Person {
        return $this->createMany($actor, $publisher, [(string) ($identity ?? Identity::create()) => $details])[0];
    }

    /** @param array<array-key,mixed> $people
     * @return list<Person>
     */
    public function createMany(AuthenticatedAccount $actor, Identity $publisher, array $people): array
    {
        $entries = $this->creations($people);

        return $this->transactionManager->run(function () use ($actor, $publisher, $entries): array {
            $account = $this->publicationAccess->actor($actor, true);
            $internal = $this->publisherQueries->key($publisher) ?? throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
            $this->actionAccess->require($account, CoreAction::PersonManage->value, $internal);
            $queries = $this->personQueries;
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
                    'person.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
                $this->audit('person.create', $account, $item->id, $item->version);
                $result[] = $item;
            }

            return $result;
        });
    }

    /** @param array<array-key,mixed> $entries
     * @return array<string,PersonDetails>
     */
    private function creations(array $entries): array
    {
        if ([] === $entries || \count($entries) > 500) {
            throw new InvalidInput('person.invalid_batch');
        }
        $result = [];
        foreach ($entries as $key => $details) {
            if (!\is_string($key) || !$details instanceof PersonDetails) {
                throw new InvalidInput('person.invalid_batch');
            }
            $identity = (string) Identity::fromString($key);
            if (isset($result[$identity])) {
                throw new InvalidInput('person.invalid_batch');
            }
            $result[$identity] = $details;
        }

        return $result;
    }

    private function audit(string $action, AccountAuthority $account, Identity $id, string $version): void
    {
        $this->operationLog->record($action, 'success', $this->clock->now(), $account, $id, null, $version);
    }

    public function catalogue(
        AuthenticatedAccount $actor,
        Identity $publisher,
        ?Identity $after = null,
        int $limit = 25,
    ): PersonPage {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('person.invalid_page_size');
        }

        return $this->transactionManager->read(function () use ($actor, $publisher, $after, $limit): PersonPage {
            $account = $this->publicationAccess->actor($actor);
            $internal = $this->publisherQueries->key($publisher) ?? throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
            $actions = $this->actionAccess;
            $manage = $actions->allows($account, CoreAction::PersonManage->value, $internal);
            if (!$manage) {
                $actions->require($account, CoreAction::PersonUse->value, $internal);
            }

            return $this->page($publisher, $internal, $after, $limit, $manage);
        });
    }

    private function page(Identity $publisher, string $internal, ?Identity $after, int $limit, bool $manage): PersonPage
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('person.invalid_page_size');
        }
        $items = $this->personQueries->page($internal, $after, $limit + 1);
        $more = \count($items) > $limit;
        if ($more) {
            array_pop($items);
        }

        return new PersonPage($publisher, $items, $more ? $items[array_key_last($items)]->id : null, $manage);
    }

    public function forPublication(
        AuthenticatedAccount $actor,
        Identity $publication,
        ?Identity $after = null,
        int $limit = 25,
        ?string $resource = null,
    ): PersonPage {
        return $this->transactionManager->read(
            function () use ($actor, $publication, $after, $limit, $resource): PersonPage {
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
                $this->publicationPeople->requireField(
                    $account,
                    (string) $row['publisher_id'],
                    $type,
                    (string) $row['id'],
                );
                $actions = $this->actionAccess;
                $actions->require($account, CoreAction::PersonUse->value, (string) $row['publisher_id']);
                $publisher = $this->storageKeys->uuid(IdentityTable::Account, (string) $row['publisher_id'])
                    ?? throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );

                $page = $this->page(
                    $publisher,
                    (string) $row['publisher_id'],
                    $after,
                    $limit,
                    $actions->allows($account, CoreAction::PersonManage->value, (string) $row['publisher_id']),
                );

                return new PersonPage(
                    $page->publisher,
                    $page->items,
                    $page->nextAfter,
                    $page->canManage,
                    $type->personRoles,
                );
            },
        );
    }

    public function editing(AuthenticatedAccount $actor, Identity $id): Person
    {
        return $this->transactionManager->read(function () use ($actor, $id): Person {
            [$row, $account] = $this->context($actor, $id, false);
            $this->actionAccess->require($account, CoreAction::PersonManage->value, (string) $row['publisher_id']);
            $this->requireSupportedReferences();

            return $this->personQueries->get((string) $row['id']);
        });
    }

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        PersonDetails $patch,
    ): Person {
        return $this->transactionManager->run(function () use ($actor, $id, $expectedVersion, $patch): Person {
            [$row, $account] = $this->context($actor, $id, true, $expectedVersion);
            $queries = $this->personQueries;
            $current = $queries->get((string) $row['id']);
            if ($current->details == $patch) {
                return $current;
            }
            $queries->replace((string) $row['id'], $patch);
            $result = $queries->get((string) $row['id']);
            $this->audit('person.update', $account, $id, $result->version);

            return $result;
        });
    }

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void
    {
        $this->transactionManager->run(function () use ($actor, $id, $expectedVersion): void {
            [$row, $account] = $this->context($actor, $id, true, $expectedVersion);
            $queries = $this->personQueries;
            $queries->get((string) $row['id']); // Unknown documents need an explicit disposition before deletion.
            if ($queries->inUse((string) $row['id'])) {
                throw new OperationFailed('person.in_use');
            }
            $queries->remove((string) $row['id']);
            $this->audit('person.delete', $account, $id, (string) $row['version']);
        });
    }
}
