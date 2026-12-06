<?php

declare(strict_types=1);

namespace Calendify\Core\Api;

/** Administrative, integration and maintenance workflows; each method checks current authority. Optional facets are explicitly nullable.
 * Typed operator capabilities are one audience inventory; individual operations remain separate services.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class Operations
{
    public function __construct(
        public ?IdentityAccess\AccountAdministrationInterface $accountAdministration = null,
        public ?IdentityAccess\RoleAssignmentsInterface $roleAssignments = null,
        public ?IdentityAccess\RoleDefinitionsInterface $roleDefinitions = null,
        public ?IdentityAccess\ProviderRoleRequestsInterface $providerRoleRequests = null,
        public ?IdentityAccess\ServiceAccountsInterface $serviceAccounts = null,
        public ?IdentityAccess\ClientCredentialsInterface $clientCredentials = null,
        public ?Operations\Importing\Imports $imports = null,
        public ?Operations\InstallationInterface $installation = null,
        public ?Operations\SystemConfigurationInterface $configuration = null,
        public ?Operations\DiagnosticsInterface $diagnostics = null,
        public ?Operations\DataRetentionInterface $retention = null,
        public ?Operations\ErasureAdministrationInterface $erasureAdministration = null,
        public ?Operations\ModerationInterface $moderation = null,
        public ?Operations\ModerationInspectionInterface $moderationInspection = null,
        public ?Operations\PreparationMaintenanceInterface $preparationMaintenance = null,
        public ?Operations\TimeDataUpgradeInterface $timeDataUpgrade = null,
        public ?Operations\MediaMaintenanceInterface $mediaMaintenance = null,
    ) {}
}
