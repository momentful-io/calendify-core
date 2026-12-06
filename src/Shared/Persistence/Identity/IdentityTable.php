<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Persistence\Identity;

use Calendify\Core\Shared\SchemaTables as Tables;

/** Internal SQL allowlist, not an extension API or a product-type enum.
 * @internal
 */
enum IdentityTable: string
{
    case Account = Tables::ACCOUNT;
    case Publication = Tables::PUBLICATION;
    case TimeRule = Tables::TIME_RULE;
    case Run = Tables::COLLECTION_RUN;
    case Placement = Tables::COLLECTION_ITEM;
    case Role = Tables::ROLE;
    case RoleAssignment = Tables::ROLE_ASSIGNMENT;
    case SocialIdentity = Tables::SOCIAL_IDENTITY;
    case AccountAction = Tables::ACCOUNT_ACTION;
    case ProviderRoleRequest = Tables::PROVIDER_REQUEST;
    case ApiCredential = Tables::API_CLIENT_CREDENTIAL;
    case ExternalIdentity = Tables::EXTERNAL_IDENTITY;
    case ImportRun = Tables::IMPORT_RUN;
}
