<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\Persistence\CategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;

/** Resolves current typed references within the publication write; no private read is implied. @internal */
final readonly class PublicationCategories
{
    public function __construct(
        private ActionAccess $actionAccess,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private CategoryQueries $categoryQueries,
    ) {}

    public function selection(string $publication): CategorySelection
    {
        return new CategorySelection(
            array_column($this->publicationCategoryQueries->forPublication($publication), 'id'),
        );
    }

    public function replace(
        AccountAuthority $account,
        string $publisher,
        TypeDefinition $type,
        string $publication,
        CategorySelection $selection,
    ): void {
        $this->requireField($account, $publisher, $type, $publication);
        $assignments = $this->publicationCategoryQueries;
        // Validate any existing category before replacing its owned segment; independent kinds remain untouched.
        $assignments->forPublication($publication);
        if ([] !== $selection->entries) {
            $this->actionAccess->require($account, CoreAction::CategoryUse->value, $publisher);
        }
        $queries = $this->categoryQueries;
        $resolved = [];
        foreach ($selection->entries as $identity) {
            $row = $queries->metadata($identity)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            if (null !== $row['publisher_id'] && (string) $row['publisher_id'] !== $publisher) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $queries->get((string) $row['id']);
            $resolved[] = (string) $row['id'];
        }
        $assignments->replace($publication, $resolved);
    }

    public function requireField(
        AccountAuthority $account,
        string $publisher,
        TypeDefinition $type,
        string $publication,
    ): void {
        if (null === $type->categoryAction) {
            throw new OperationFailed('publication.categories_not_supported');
        }
        $this->actionAccess->require($account, $type->categoryAction, $publisher, $publication);
    }
}
