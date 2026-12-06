<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\MainCollectionChoices;
use Calendify\Core\Api\Publishing\Dto\MainCollectionOption;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Publishing\Persistence\MainCollectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;

/** Select current relationships and readable titles using nonlocking SQL. Do not hydrate unrelated private authored data through per-item reads.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MainCollectionChoicesReader
{
    public function __construct(
        private TypeRegistry $types,
        private InheritanceScope $inheritanceScope,
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private MainCollectionQueries $mainCollectionQueries,
        private Persistence\MembershipQueries $membershipQueries,
        private PublicationQueries $publicationQueries,
        private PublicationViewMapper $publicationWorkflow,
        private RoleGrants $roleGrants,
    ) {}

    public function read(
        AuthenticatedAccount $actor,
        Identity $id,
        string $locale,
        ?Identity $after,
        int $limit,
    ): MainCollectionChoices {
        $this->query($locale, $limit);

        return $this->transactionManager->read(
            function () use ($actor, $id, $locale, $after, $limit): MainCollectionChoices {
                $access = $this->publicationAccess;
                $account = $access->actor($actor);
                $row = $access->metadata(
                    $id,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: true,
                )
                    ?: throw new OperationFailed(
                        'resource.not_found',
                        failureKind: FailureKind::NotFound,
                        failureCode: 'resource.not_found',
                    );
                $access->requireAction(
                    $account,
                    $row,
                    $this->types->definition((string) $row['type_key'])->manageAction,
                );
                if (!$access->readable($row, $account)) {
                    return new MainCollectionChoices(
                        $id,
                        (string) $row['version'],
                        false,
                        null,
                        [],
                        null,
                        PublicationKind::from((string) $row['kind']),
                    );
                }
                [$known, $current] = $this->current($row, $account, $locale);
                $rows = $this->parents((string) $row['id'], $account, $after, $limit);
                $more = \count($rows) > $limit;
                $options = [];
                foreach (\array_slice($rows, 0, $limit) as $parent) {
                    $options[] = $this->option($parent, $locale);
                }
                $last = end($options);

                return new MainCollectionChoices(
                    $id, (string) $row['version'], $known, $current, $options,
                    $more && false !== $last ? (string) $last->id : null, PublicationKind::from((string) $row['kind']),
                );
            },
        );
    }

    private function query(string $locale, int $limit): void
    {
        if ($limit < 1 || $limit > 100 || \strlen($locale) > 35
            || !preg_match(
                '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/',
                $locale,
            )) {
            throw new InvalidInput('main_collection.invalid_query');
        }
    }

    /** @param array<string,mixed> $child
     * @return array{bool,?MainCollectionOption}
     */
    private function current(array $child, AccountAuthority $account, string $locale): array
    {
        $internal = $child['main_collection_id'];
        if (null === $internal) {
            return [true, null];
        }
        $identity = $this->mainCollectionQueries->identity((string) $internal);
        $row = null === $identity
            ? false
            : ($this->publicationAccess)->metadata(
                $identity,
                mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                registered: true,
            );
        if (false === $row || 'collection' !== $row['kind'] || !$this->publicationAccess->readable($row, $account)
            || false === $this->membershipQueries->requiredMainMembership($row, $child)) {
            return [false, null];
        }

        return [true, $this->option($row, $locale)];
    }

    /** @param array<string,mixed> $row */
    private function option(array $row, string $locale): MainCollectionOption
    {
        [$title, $language] = $this->publicationWorkflow->title($row, $locale);

        return new MainCollectionOption(Identity::fromBytes((string) $row['public_uuid']), $title, $language);
    }

    /** @return list<array<string,mixed>> */
    private function parents(string $child, AccountAuthority $account, ?Identity $after, int $limit): array
    {
        $access = $this->publicationAccess;
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $result = [];
        do {
            $uuids = $this->mainCollectionQueries->parents($child, $after, 100);
            $rows = $this->publicationQueries->readMetadata(
                $uuids,
                InheritanceScope::SamePublisher === $this->inheritanceScope,
                true,
            );
            foreach ($access->readableBatch($rows, $account, $scope) as $row) {
                $result[] = $row;
                if (\count($result) > $limit) {
                    return $result;
                }
            }
            $last = end($uuids);
            $after = false === $last ? null : Identity::fromBytes($last);
        } while (100 === \count($uuids));

        return $result;
    }
}
