<?php

declare(strict_types=1);
use Calendify\Core\Api\Host\ApiAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\ClientAccessInterface;
use Calendify\Core\Api\IdentityAccess\HumanAccessInterface;
use Calendify\Core\Api\IdentityAccess\SocialHumanAccessInterface;
use Calendify\Core\Module\Accounts\Authentication\AccessJwt;
use Calendify\Core\Module\Accounts\Authentication\ApiAccess;
use Calendify\Core\Module\Accounts\Authentication\ClientJwt;
use Calendify\Core\Module\Accounts\Authentication\HumanAccess;
use Calendify\Core\Module\Accounts\Authentication\Sessions;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Clients\ClientAccess;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Accounts\Http\AccountSettingsPreconditions;
use Calendify\Core\Module\Accounts\Http\ProviderProofContext;
use Calendify\Core\Module\Accounts\Http\Security\BearerAuthenticator;
use Calendify\Core\Module\Accounts\Http\SocialContext;
use Calendify\Core\Module\Accounts\Http\State\AccountIdentityProcessor;
use Calendify\Core\Module\Accounts\Http\State\AccountLoginMethodsProvider;
use Calendify\Core\Module\Accounts\Http\State\AccountProfileState;
use Calendify\Core\Module\Accounts\Http\State\AccountSettingsProvider;
use Calendify\Core\Module\Accounts\Http\State\CaptchaProcessor;
use Calendify\Core\Module\Accounts\Http\State\CaptchaProvider;
use Calendify\Core\Module\Accounts\Http\State\ClientTokenProcessor;
use Calendify\Core\Module\Accounts\Http\State\CurrentAccountProvider;
use Calendify\Core\Module\Accounts\Http\State\LinkedProvidersProcessor;
use Calendify\Core\Module\Accounts\Http\State\ManagedAccountState;
use Calendify\Core\Module\Accounts\Http\State\OwnershipProcessor;
use Calendify\Core\Module\Accounts\Http\State\OwnershipProvider;
use Calendify\Core\Module\Accounts\Http\State\PasswordActionsProcessor;
use Calendify\Core\Module\Accounts\Http\State\ProfileAddressProvider;
use Calendify\Core\Module\Accounts\Http\State\ProviderProofProcessor;
use Calendify\Core\Module\Accounts\Http\State\ProviderRoleRequestProcessor;
use Calendify\Core\Module\Accounts\Http\State\ProviderRoleRequestProvider;
use Calendify\Core\Module\Accounts\Http\State\RegistrationProcessor;
use Calendify\Core\Module\Accounts\Http\State\SessionProcessor;
use Calendify\Core\Module\Accounts\Http\State\SessionRevocationProcessor;
use Calendify\Core\Module\Accounts\Http\State\SocialAuthorizationProcessor;
use Calendify\Core\Module\Accounts\Http\State\SocialCompletionState;
use Calendify\Core\Module\Accounts\Http\State\SocialProvidersProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API authentication and account adapters. */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.accounts.http.state.accountidentityprocessor', AccountIdentityProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => AccountIdentityProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.accountprofilestate', AccountProfileState::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.writestate')])->tag('api_platform.state_provider', ['key' => AccountProfileState::class])->tag('api_platform.state_processor', ['key' => AccountProfileState::class]);
    $services->set('calendify.core.module.accounts.http.state.accountsettingsprovider', AccountSettingsProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.http.accountsettingspreconditions')])->tag('api_platform.state_provider', ['key' => AccountSettingsProvider::class]);
    $services->set('calendify.core.module.accounts.http.accountsettingspreconditions', AccountSettingsPreconditions::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')]);
    $services->set('calendify.core.module.accounts.http.state.captchaprocessor', CaptchaProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => CaptchaProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.captchaprovider', CaptchaProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => CaptchaProvider::class]);
    $services->set('calendify.core.module.accounts.http.state.clienttokenprocessor', ClientTokenProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => ClientTokenProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.ownershipprocessor', OwnershipProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => OwnershipProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.ownershipprovider', OwnershipProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => OwnershipProvider::class]);
    $services->set('calendify.core.module.accounts.http.state.passwordactionsprocessor', PasswordActionsProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => PasswordActionsProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.profileaddressprovider', ProfileAddressProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => ProfileAddressProvider::class]);
    $services->set('calendify.core.module.accounts.http.state.providerproofprocessor', ProviderProofProcessor::class)->private()->autowire()->autoconfigure()->args(['$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.http.providerproofcontext')])->tag('api_platform.state_processor', ['key' => ProviderProofProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.accountloginmethodsprovider', AccountLoginMethodsProvider::class)->private()->autowire()->autoconfigure()->args(['$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.http.providerproofcontext')])->tag('api_platform.state_provider', ['key' => AccountLoginMethodsProvider::class]);
    $services->set('calendify.core.module.accounts.http.state.providerrolerequestprocessor', ProviderRoleRequestProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => ProviderRoleRequestProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.providerrolerequestprovider', ProviderRoleRequestProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => ProviderRoleRequestProvider::class]);
    $services->set('calendify.core.module.accounts.http.state.registrationprocessor', RegistrationProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => RegistrationProcessor::class]);
    $services->set('calendify.core.module.accounts.http.security.bearerauthenticator', BearerAuthenticator::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$problems' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.problems')]);
    $services->set('calendify.core.module.accounts.http.state.sessionprocessor', SessionProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => SessionProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.sessionrevocationprocessor', SessionRevocationProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => SessionRevocationProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.socialprovidersprovider', SocialProvidersProvider::class)->args(['$social' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.http.socialcontext')])->tag('api_platform.state_provider', ['key' => SocialProvidersProvider::class]);
    $services->set('calendify.core.module.accounts.http.state.socialauthorizationprocessor', SocialAuthorizationProcessor::class)->args(['$social' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.http.socialcontext')])->tag('api_platform.state_processor', ['key' => SocialAuthorizationProcessor::class]);
    $services->set('calendify.core.module.accounts.http.state.socialcompletionstate', SocialCompletionState::class)->args(['$social' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.http.socialcontext')])->tag('api_platform.state_provider', ['key' => SocialCompletionState::class])->tag('api_platform.state_processor', ['key' => SocialCompletionState::class]);
    $services->set('calendify.core.module.accounts.http.state.currentaccountprovider', CurrentAccountProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => CurrentAccountProvider::class]);
    $services->set('calendify.core.module.accounts.http.state.managedaccountstate', ManagedAccountState::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => ManagedAccountState::class])->tag('api_platform.state_processor', ['key' => ManagedAccountState::class]);
    $services
        ->alias(
            'calendify.api.bearer_authenticator',
            'calendify.core.module.accounts.http.security.bearerauthenticator',
        )->public();
    $services
        ->set('calendify.core.module.accounts.clients.clientloginworkflow', ClientLoginWorkflow::class)->args(
            [
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$securityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.persistence.securityqueries',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
                '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.log.operationlog',
                ),
            ],
        );
    $services
        ->set('calendify.core.module.accounts.clients.clientlogin', ClientLogin::class)->args(
            [
                '$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.clients.clientloginworkflow',
                ),
                '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.security.securitylimits',
                ),
            ],
        );
    $services
        ->set('calendify.core.module.accounts.authentication.clientjwt', ClientJwt::class)->args(
            [
                '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
                '$issuer' => $config['issuer'],
                '$audience' => $config['audience'],
                '$currentKeyId' => $config['current_key_id'],
                '$signingKey' => $config['signing_key'],
                '$publicKeys' => $config['public_keys'],
            ],
        );
    $services
        ->set('calendify.core.module.accounts.clients.clientaccess', ClientAccess::class)->args(
            [
                '$login' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.clients.clientlogin',
                ),
                '$jwt' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.authentication.clientjwt',
                ),
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
            ],
        )->lazy();
    $services
        ->set('calendify.core.module.accounts.authentication.accessjwt', AccessJwt::class)->args(
            [
                '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
                '$issuer' => $config['issuer'],
                '$audience' => $config['audience'],
                '$currentKeyId' => $config['current_key_id'],
                '$signingKey' => $config['signing_key'],
                '$publicKeys' => $config['public_keys'],
            ],
        );
    $services
        ->set('calendify.core.module.accounts.authentication.apiaccess', ApiAccess::class)->args(
            [
                '$jwt' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.authentication.accessjwt',
                ),
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
            ],
        )->lazy();
    $services
        ->alias(ApiAuthenticationInterface::class, 'calendify.core.module.accounts.authentication.apiaccess')
        ->public();
    $services->alias(ClientAccessInterface::class, 'calendify.core.module.accounts.clients.clientaccess')->public();
    $services->set('calendify.core.module.accounts.http.socialcontext', SocialContext::class)->args([
        '$proofs' => $config['human_sessions'] ? \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.social.api_proofs')->nullOnInvalid() : null,
        '$links' => $config['human_sessions'] ? \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.social.api_links')->nullOnInvalid() : null,
        '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'),
    ]);
    $services->set('calendify.core.module.accounts.http.providerproofcontext', ProviderProofContext::class)->args([
        '$proofs' => $config['human_sessions'] ? \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.social.api_proofs')->nullOnInvalid() : null,
        '$links' => $config['human_sessions'] ? \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.social.api_links')->nullOnInvalid() : null,
        '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'),
    ]);
    $services->set('calendify.core.module.accounts.http.state.linkedprovidersprocessor', LinkedProvidersProcessor::class)->args([
        '$links' => $config['human_sessions'] ? \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.social.api_links')->nullOnInvalid() : null,
        '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'),
    ])->tag('api_platform.state_processor', ['key' => LinkedProvidersProcessor::class]);
    if ($config['human_sessions']) {
        $services
            ->set('calendify.api.session_store', SessionWorkflow::class)->args([
                '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.connection',
                ),
                '$lifetimeSeconds' => 2592000,
                '$purpose' => 'api',
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
                '$sessionAuthorities' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.sessionauthorities',
                ),
                '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.accounts.persistence.accountqueries',
                ),
                '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.log.operationlog',
                ),
            ]);
        $services
            ->set('calendify.api.sessions', Sessions::class)->args(
                [
                    '$login' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.core.module.accounts.authentication.login',
                    ),
                    '$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.api.session_store',
                    ),
                    '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.core.account_limits',
                    ),
                    '$social' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.core.social.api_authentication',
                    )->nullOnInvalid(),
                ],
            );
        $services
            ->set('calendify.core.module.accounts.authentication.humanaccess', HumanAccess::class)->args(
                [
                    '$sessions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.api.sessions',
                    ),
                    '$jwt' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.core.module.accounts.authentication.accessjwt',
                    ),
                    '$accounts' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.core.accounts',
                    ),
                    '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.core.orchestration.transactionmanager',
                    ),
                    '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                        'calendify.core.shared.installation.installationguard',
                    ),
                ],
            )->lazy();
        $services
            ->alias(HumanAccessInterface::class, 'calendify.core.module.accounts.authentication.humanaccess')
            ->public();
        $services
            ->alias(SocialHumanAccessInterface::class, 'calendify.core.module.accounts.authentication.humanaccess')
            ->public();
    }
};
