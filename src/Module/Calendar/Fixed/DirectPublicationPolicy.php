<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Fixed;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Module\Calendar\Cache\PreparationAssurance;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;

/** Current direct-leaf policy equivalence; every representative is checked by the shared Core policy.
 * @internal
 */
final readonly class DirectPublicationPolicy
{
    public function __construct(
        private CollectionClassification $collectionClassification,
        private PublicationReadRows $publicationReadRowsForCompactForSnapshot,
        private PublicationAccess $publicationAccess,
        private FixedReadQueries $fixedReadQueries,
    ) {}

    /**
     * Verify current source bindings and admit policy groups before candidate hydration.
     * Excessive current policy groups retain the general reader.
     *
     * @return array{predicate: string, publishers: list<string>, classification:array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int}}|null
     */
    public function admit(
        string $parent,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        PreparationAssurance $assurance,
    ): ?array {
        $scope->requireAccount($account);
        $metadata = $assurance->classification($parent, fn(): array => $this->collectionClassification->read($parent));
        if (\count($metadata['ids']) > 500) {
            return null;
        }
        $groups = $this->publicationReadRowsForCompactForSnapshot->load($metadata['ids']);
        if (!$this->bindingsMatch($groups, $metadata['guards'])) {
            $metadata = $assurance->classification(
                $parent,
                fn(): array => $this->collectionClassification->read($parent),
                true,
            );
            if (\count($metadata['ids']) > 500) {
                return null;
            }
            $groups = $this->publicationReadRowsForCompactForSnapshot->load($metadata['ids']);
            if (!$this->bindingsMatch($groups, $metadata['guards'])) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
        }
        if (!$this->supports($groups)) {
            return null;
        }
        $allowed = $this->authorize($groups, $account, $scope, $parent);
        $allowed['classification'] = $metadata;

        return $allowed;
    }

    /** @param list<array<string,mixed>> $groups
     * @param array<string,string> $guards
     */
    private function bindingsMatch(array $groups, array $guards): bool
    {
        if (\count($groups) !== \count($guards)) {
            return false;
        }
        foreach ($groups as $row) {
            if (($guards['p' . $row['id']] ?? null) !== CollectionClassification::guard($row)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<array<string, mixed>> $groups */
    private function supports(array $groups): bool
    {
        return \count($groups) <= 500;
    }

    /**
     * @param list<array<string,mixed>> $groups
     *
     * @return array{predicate:string,publishers:list<string>}
     */
    private function authorize(
        array $groups,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        string $root,
    ): array {
        $terms = $publishers = [];
        $access = $this->publicationAccess;
        foreach ($groups as $row) {
            if (!$access->readable($row, $account, $scope->withoutDirectGrant((string) $row['id']))) {
                continue;
            }
            $terms[] = $this->fixedReadQueries->groupTerm($row, $account?->client?->publication);
            $publishers['p' . $row['publisher_id']] = (string) $row['publisher_id'];
        }

        foreach (array_chunk($scope->publicationExceptions(), 500) as $batch) {
            $ids = array_map(strval(...), $this->fixedReadQueries->exceptionalDirectChildren($root, $batch));
            $rows = $this->publicationReadRowsForCompactForSnapshot->load($ids);
            foreach ($access->readableBatch($rows, $account, $scope) as $row) {
                $terms[] = $this->fixedReadQueries->publicationTerm((string) $row['id']);
                $publishers['p' . $row['publisher_id']] = (string) $row['publisher_id'];
            }
        }

        return ['predicate' => $this->fixedReadQueries->anyTerms($terms), 'publishers' => array_values($publishers)];
    }
}
