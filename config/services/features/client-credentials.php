<?php

declare(strict_types=1);
use Calendify\Core\Api\IdentityAccess\ClientCredentialsInterface;
use Calendify\Core\Api\IdentityAccess\ServiceAccountsInterface;
use Calendify\Core\Module\Accounts\Clients\ClientCredentials;
use Calendify\Core\Module\Accounts\Clients\ServiceAccounts;
use Calendify\Core\Module\Accounts\Console\ClientCredentialCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Integration client credentials (client_credentials.enabled). */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services
        ->set(
            'calendify.core.module.accounts.clients.serviceaccounts',
            ServiceAccounts::class,
        )->args(
            [
                '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.clock',
                ),
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$serviceAccountWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.clients.serviceaccountworkflow',
                ),
            ],
        )->lazy();
    $services
        ->alias(
            ServiceAccountsInterface::class,
            'calendify.core.module.accounts.clients.serviceaccounts',
        )->public();
    $services
        ->set(
            'calendify.core.module.accounts.clients.clientcredentials',
            ClientCredentials::class,
        )->args([
            '$maximumLifetimeSeconds' => $config['client_credentials']['maximum_lifetime_seconds'],
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$clientCredentialQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.clientcredentialqueries',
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
            '$clientCredentialWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.clients.clientcredentialworkflow',
            ),
        ])->lazy();
    $services
        ->alias(
            ClientCredentialsInterface::class,
            'calendify.core.module.accounts.clients.clientcredentials',
        )->public();
    $services->set(
        'calendify.core.module.accounts.console.clientcredentialcommand',
        ClientCredentialCommand::class,
    );
};
