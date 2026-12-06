<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\CategoryPage;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Value\Identity;

/** Null publisher selects public installation vocabulary, never all publisher catalogues. */
interface CategoryApiInterface
{
    public function create(AuthenticatedAccount $actor, ?Identity $publisher, CategoryDetails $details): Category;

    public function catalogue(
        ?AuthenticatedAccount $actor,
        ?Identity $publisher,
        ?Identity $after = null,
        int $limit = 25,
    ): CategoryPage;

    /** One explicitly selected vocabulary; target-derived grants, no publication preview. */
    public function forPublication(
        AuthenticatedAccount $actor,
        Identity $publication,
        bool $global = false,
        ?Identity $after = null,
        int $limit = 25,
        ?string $resource = null,
    ): CategoryPage;

    /** @phpstan-impure */
    public function get(?AuthenticatedAccount $actor, Identity $id): Category;

    public function editing(AuthenticatedAccount $actor, Identity $id): Category;

    /** Replace complete authored details after current permission and revision checks. */
    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        CategoryDetails $patch,
    ): Category;

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void;
}
