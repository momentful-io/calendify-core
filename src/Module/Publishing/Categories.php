<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\CategoryApiInterface;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\CategoryPage;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Publishing\Persistence\CategoryQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Psr\Clock\ClockInterface;

/** Explicit vocabulary scope/typed DTO/domain/authority/transaction/audit dependencies at one operation boundary.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Categories implements CategoryApiInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TypeRegistry $types,
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private CategoryQueries $categoryQueries,
        private PublicationCategories $publicationCategories,
        private StorageKeys $storageKeys,
        private PublisherQueries $publisherQueries,
        private OperationLog $operationLog,
    ) {}

    public function create(AuthenticatedAccount $actor, ?Identity $publisher, CategoryDetails $details): Category
    {
        return $this->transactionManager->run(function () use ($actor, $publisher, $details): Category {
            $account = $this->publicationAccess->actor($actor, true);
            $scope = $this->scope($publisher);
            $this->actionAccess->require($account, CoreAction::CategoryManage->value, $scope);
            $result = $this->categoryQueries->insert($scope, $details);
            $this->audit('category.create', $account, $result);

            return $result;
        });
    }

    private function scope(?Identity $publisher): ?string
    {
        return null === $publisher
            ? null
            : ($this->publisherQueries->key($publisher) ?? throw new OperationFailed(
                'resource.not_found', failureKind: FailureKind::NotFound, failureCode: 'resource.not_found',
            ));
    }

    private function audit(string $action, AccountAuthority $account, Category $category): void
    {
        $this->operationLog->record(
            $action,
            'success',
            $this->clock->now(),
            $account,
            $category->id,
            null,
            $category->version,
        );
    }

    public function catalogue(
        ?AuthenticatedAccount $actor,
        ?Identity $publisher,
        ?Identity $after = null,
        int $limit = 25,
    ): CategoryPage {
        return $this->transactionManager->read(function () use ($actor, $publisher, $after, $limit): CategoryPage {
            $account = $this->publicationAccess->actor($actor);
            if (null !== $publisher && null === $account) {
                throw new OperationFailed(
                    'authentication.required',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $scope = $this->scope($publisher);
            $manage = $this->readable($account, $scope);

            return $this->page($publisher, $scope, $after, $limit, $manage);
        });
    }

    private function readable(?AccountAuthority $account, ?string $publisher): bool
    {
        $actions = $this->actionAccess;
        $manage = null !== $account && $actions->allows($account, CoreAction::CategoryManage->value, $publisher);
        if (null !== $publisher && !$manage) {
            if (null === $account) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $actions->require($account, CoreAction::CategoryUse->value, $publisher);
        }

        return $manage;
    }

    private function page(
        ?Identity $publisher,
        ?string $scope,
        ?Identity $after,
        int $limit,
        bool $manage,
    ): CategoryPage {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('category.invalid_page_size');
        }
        $items = $this->categoryQueries->page($scope, $after, $limit + 1);
        $more = \count($items) > $limit;
        if ($more) {
            array_pop($items);
        }

        return new CategoryPage($publisher, $items, $more ? $items[array_key_last($items)]->id : null, $manage);
    }

    public function forPublication(
        AuthenticatedAccount $actor,
        Identity $publication,
        bool $global = false,
        ?Identity $after = null,
        int $limit = 25,
        ?string $resource = null,
    ): CategoryPage {
        return $this->transactionManager->read(
            function () use ($actor, $publication, $global, $after, $limit, $resource): CategoryPage {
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
                $this->publicationCategories->requireField(
                    $account,
                    (string) $row['publisher_id'],
                    $type,
                    (string) $row['id'],
                );
                $this->actionAccess->require($account, CoreAction::CategoryUse->value, (string) $row['publisher_id']);
                $scope = $global ? null : (string) $row['publisher_id'];
                $publisher = null === $scope ? null : ($this->storageKeys)->uuid(IdentityTable::Account, $scope);

                return $this->page(
                    $publisher,
                    $scope,
                    $after,
                    $limit,
                    $this->actionAccess->allows($account, CoreAction::CategoryManage->value, $scope),
                );
            },
        );
    }

    public function editing(AuthenticatedAccount $actor, Identity $id): Category
    {
        return $this->transactionManager->read(function () use ($actor, $id): Category {
            [$row] = $this->context($actor, $id, false);

            return $this->categoryQueries->get((string) $row['id']);
        });
    }

    /** @return array{array<string,mixed>,AccountAuthority} */
    private function context(AuthenticatedAccount $actor, Identity $id, bool $write, ?string $version = null): array
    {
        $account = $this->publicationAccess->actor($actor, $write);
        $queries = $this->categoryQueries;
        $row = $queries->metadata($id, $write)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $this->actionAccess->require(
            $account,
            CoreAction::CategoryManage->value,
            null === $row['publisher_id'] ? null : (string) $row['publisher_id'],
        );
        if ($write && (string) $row['version'] !== $version) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        if ($queries->hasUnmanagedReferences()) {
            throw new OperationFailed('category.references_require_resolution');
        }

        return [$row, $account];
    }

    public function get(?AuthenticatedAccount $actor, Identity $id): Category
    {
        return $this->transactionManager->read(function () use ($actor, $id): Category {
            $account = $this->publicationAccess->actor($actor);
            $queries = $this->categoryQueries;
            $row = $queries->metadata($id)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $this->readable($account, null === $row['publisher_id'] ? null : (string) $row['publisher_id']);

            return $queries->get((string) $row['id']);
        });
    }

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        CategoryDetails $patch,
    ): Category {
        return $this->transactionManager->run(function () use ($actor, $id, $expectedVersion, $patch): Category {
            [$row, $account] = $this->context($actor, $id, true, $expectedVersion);
            $queries = $this->categoryQueries;
            $current = $queries->get((string) $row['id']);
            if ($current->details == $patch) {
                return $current;
            }
            $queries->replace((string) $row['id'], $patch);
            $result = $queries->get((string) $row['id']);
            $this->audit('category.update', $account, $result);

            return $result;
        });
    }

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void
    {
        $this->transactionManager->run(function () use ($actor, $id, $expectedVersion): void {
            [$row, $account] = $this->context($actor, $id, true, $expectedVersion);
            $queries = $this->categoryQueries;
            $current = $queries->get((string) $row['id']);
            if ($queries->inUse((string) $row['id'])) {
                throw new OperationFailed('category.in_use');
            }
            $queries->remove((string) $row['id']);
            $this->audit('category.delete', $account, $current);
        });
    }
}
