<?php

declare(strict_types=1);
use Calendify\Core\Api\IdentityAccess\AccountAdministrationInterface;
use Calendify\Core\Api\IdentityAccess\OwnershipInterface;
use Calendify\Core\Api\IdentityAccess\ProfileAddressesInterface;
use Calendify\Core\Api\IdentityAccess\ProviderRoleRequestsInterface;
use Calendify\Core\Api\IdentityAccess\RoleAssignmentsInterface;
use Calendify\Core\Api\IdentityAccess\RoleDefinitionsInterface;
use Calendify\Core\Module\Accounts\Administration\ProviderRoleRequests;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Administration\RoleDefinitions;
use Calendify\Core\Module\Accounts\Configuration\RoleConfigurationWarmer;
use Calendify\Core\Module\Accounts\Console\AccountAdministrationCommand;
use Calendify\Core\Module\Accounts\Console\RoleAdministrationCommand;
use Calendify\Core\Module\Accounts\Ownership\Ownership;
use Calendify\Core\Module\Accounts\Ownership\OwnershipAcceptance;
use Calendify\Core\Module\Accounts\Ownership\OwnershipProposals;
use Calendify\Core\Module\Accounts\Ownership\OwnershipRoles;
use Calendify\Core\Module\Accounts\Profile\ProfileAddresses;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Role, account, profile-address, ownership and provider-role administration. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set(
            'calendify.core.module.accounts.configuration.roleconfigurationwarmer',
            RoleConfigurationWarmer::class,
        )->args(
            [
                '$rules' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.configuration.rolerules',
                ),
            ],
        );
    $services
        ->set('calendify.core.module.accounts.administration.roleassignments', RoleAssignments::class)->args([
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.currentaccount',
            ),
            '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.actionaccess',
            ),
            '$securityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.securityqueries',
            ),
            '$roleGrantWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.administration.rolegrantworkflow',
            ),
            '$ownershipQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.ownershipqueries',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
        ])->lazy();
    $services
        ->set(
            'calendify.core.module.accounts.administration.roledefinitions',
            RoleDefinitions::class,
        )->args(
            [
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$administrationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.persistence.administrationqueries',
                ),
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
                '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.actionaccess',
                ),
            ],
        )->lazy();
    $services
        ->alias(
            AccountAdministrationInterface::class,
            'calendify.core.module.accounts.administration.accountadministration',
        )->public();
    $services
        ->set(
            'calendify.core.module.accounts.profile.profileaddresses',
            ProfileAddresses::class,
        )->args(
            [
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$accountStore' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.persistence.accountstore',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
                '$accountProfiles' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.profile.accountprofiles',
                ),
            ],
        )->lazy();
    $services
        ->alias(
            ProfileAddressesInterface::class,
            'calendify.core.module.accounts.profile.profileaddresses',
        )->public();
    $services
        ->alias(
            RoleDefinitionsInterface::class,
            'calendify.core.module.accounts.administration.roledefinitions',
        )->public();
    $services->set(
        'calendify.core.module.accounts.console.accountadministrationcommand',
        AccountAdministrationCommand::class,
    );
    $services->set(
        'calendify.core.module.accounts.console.roleadministrationcommand',
        RoleAdministrationCommand::class,
    )->args(['$knownActions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.knownactions')]);
    $services
        ->set(
            'calendify.core.module.accounts.administration.providerrolerequests',
            ProviderRoleRequests::class,
        )->args([
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$acceptRequests' => $config['provider_role_requests_enabled'],
            '$dailyMaximum' => $config['provider_role_requests_daily_maximum'],
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$providerRoleRequestQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.providerrolerequestqueries',
            ),
            '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.actionaccess',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.currentaccount',
            ),
            '$securityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.securityqueries',
            ),
            '$roleGrantWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.administration.rolegrantworkflow',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
        ])->lazy();
    $services
        ->alias(
            ProviderRoleRequestsInterface::class,
            'calendify.core.module.accounts.administration.providerrolerequests',
        )->public();
    $services->set('calendify.core.module.accounts.ownership.ownershipproposals', OwnershipProposals::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$ownershipQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.ownershipqueries'), '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'), '$ownershipPresentation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.ownership.ownershippresentation'), '$roleGrantWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.administration.rolegrantworkflow'), '$securityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.securityqueries'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog'), '$ownershipAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.ownershipaccess')]);
    $services->set('calendify.core.module.accounts.ownership.ownershipacceptance', OwnershipAcceptance::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$ownershipQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.ownershipqueries'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'), '$ownershipPresentation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.ownership.ownershippresentation'), '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'), '$roleGrantWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.administration.rolegrantworkflow'), '$securityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.securityqueries'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog'), '$ownershipAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.ownershipaccess')]);
    $services->set('calendify.core.module.accounts.ownership.ownership', Ownership::class)->args(['$proposals' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.ownership.ownershipproposals'), '$acceptance' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.ownership.ownershipacceptance'), '$roleChoices' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.ownership.ownershiproles')])->lazy();
    $services->set('calendify.core.module.accounts.ownership.ownershiproles', OwnershipRoles::class)->args(['$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'), '$ownershipQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.ownershipqueries'), '$ownershipAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.ownershipaccess')]);
    $services->alias(OwnershipInterface::class, 'calendify.core.module.accounts.ownership.ownership')->public();
    $services->alias(RoleAssignmentsInterface::class, 'calendify.core.module.accounts.administration.roleassignments')->public();
};
