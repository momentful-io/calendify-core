<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Doctrine\DBAL\Connection;

/** Core-owned private capture, never an adapter/serialization DTO.
 * @internal
 */
final readonly class PersonalSourceSnapshot
{
    public PublicationReadScope $scope;

    /**
     * @param list<PersonalSelectionSource> $selections
     * @param list<PersonalRunSource> $runs
     */
    public function __construct(
        public AccountAuthority $owner,
        public array $selections,
        public array $runs,
        public Connection $connection,
        private RoleGrants $roleGrants,
    ) {
        $this->scope = new PublicationReadScope(account: $owner, roleGrants: $this->roleGrants);
    }
}
