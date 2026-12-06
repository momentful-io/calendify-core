<?php

declare(strict_types=1);
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Host\GuardedSessionWritesInterface;
use Calendify\Core\Api\IdentityAccess\AccountIdentityInterface;
use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\LinkedProvidersInterface;
use Calendify\Core\Api\IdentityAccess\NativeSessionsInterface;
use Calendify\Core\Api\IdentityAccess\PasswordRecoveryInterface;
use Calendify\Core\Api\IdentityAccess\ProviderProofInterface;
use Calendify\Core\Api\IdentityAccess\RegistrationInterface;
use Calendify\Core\Api\IdentityAccess\SocialAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\SocialNativeSessionsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialEmailPolicy;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialProviderType;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaPresentation;
use Calendify\Core\Integration\Contract\IdentityAccess\ConfirmationDelivery;
use Calendify\Core\Module\Accounts\Authentication\Captcha;
use Calendify\Core\Module\Accounts\Authentication\LocalCaptchaPresentation;
use Calendify\Core\Module\Accounts\Authentication\Login;
use Calendify\Core\Module\Accounts\Authentication\LoginWorkflow;
use Calendify\Core\Module\Accounts\Authentication\NativeSessionWrites;
use Calendify\Core\Module\Accounts\Authentication\PasswordBlocklist;
use Calendify\Core\Module\Accounts\Authentication\PasswordPolicy;
use Calendify\Core\Module\Accounts\Authentication\PasswordRecovery;
use Calendify\Core\Module\Accounts\Authentication\Sessions;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Configuration\CaptchaConfiguration;
use Calendify\Core\Module\Accounts\Configuration\SocialProviderConfiguration;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Identity\IdentityChanges;
use Calendify\Core\Module\Accounts\Persistence\FileCaptchaStore;
use Calendify\Core\Module\Accounts\Registration\Registration;
use Calendify\Core\Module\Accounts\Registration\RegistrationConfirmation;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Registration\RegistrationPolicy;
use Calendify\Core\Module\Accounts\Registration\RegistrationWorkflow;
use Calendify\Core\Module\Accounts\Social\LinkedProviders;
use Calendify\Core\Module\Accounts\Social\OAuth\KnpSocialProvider;
use Calendify\Core\Module\Accounts\Social\ProviderLinkWorkflow;
use Calendify\Core\Module\Accounts\Social\ProviderProofs;
use Calendify\Core\Module\Accounts\Social\ProviderProofWorkflow;
use Calendify\Core\Module\Accounts\Social\SocialAuthentication;
use Calendify\Core\Module\Accounts\Social\SocialSignup;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Shared\Security\PrivateSecurityDirectory;
use Calendify\Core\Shared\Security\SecurityLimits;
use KnpU\OAuth2ClientBundle\Client\OAuth2PKCEClient;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/** Native accounts, sessions, registration, recovery, identity changes, CAPTCHA and social sign-in (accounts.enabled). */
return static function (ContainerConfigurator $container, array $config): void {
    $registrationServices = static function (ContainerConfigurator $container, array $config): void {
        $services = $container->services();
        $services->set('calendify.core.module.accounts.registration.registrationworkflow', RegistrationWorkflow::class)->args(['$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$storageKeys' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.persistence.connection.storagekeys'), '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability'), '$accountReservations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.identity.accountreservations'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager')]);
        $services->set('calendify.core.module.accounts.registration.registrationconfirmation', RegistrationConfirmation::class)->args(['$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$accountReservations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.identity.accountreservations'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$registrationDefaultRoles' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationdefaultroles'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog')]);
        $services->set('calendify.core.module.accounts.registration.registration', Registration::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationworkflow'), '$confirmation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationconfirmation'), '$hasher' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.password_hasher'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$policy' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationpolicy'), '$delivery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(ConfirmationDelivery::class), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$captcha' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CaptchaInterface::class)->nullOnInvalid()])->lazy();
        $services->alias(RegistrationInterface::class, 'calendify.core.module.accounts.registration.registration')->public();
    };
    $socialSignup = static function (ContainerConfigurator $container, array $config, array $registration): void {
        $services = $container->services();
        $overrides = [];
        foreach ($config['providers'] as $key => $provider) {
            if (\null !== $provider['signup_email_policy']) {
                $overrides[$key] = SocialEmailPolicy::from($provider['signup_email_policy']);
            }
        }
        $services->set('calendify.core.module.accounts.configuration.socialsignupconfiguration', SocialSignupConfiguration::class)->args(['$enabled' => \true, '$emailPolicy' => SocialEmailPolicy::from($config['signup']['email_policy']), '$providerEmailPolicies' => $overrides]);
        $services->set('calendify.core.module.accounts.registration.registrationidentitypolicy', RegistrationIdentityPolicy::class)->args(['$allowedEmailHosts' => $registration['allowed_email_hosts'], '$blockedEmailHosts' => $registration['blocked_email_hosts'], '$blockedUsernameFragments' => $registration['blocked_username_fragments']]);
        $services->set('calendify.core.module.accounts.social.socialsignupworkflow', SocialSignupWorkflow::class)->args(['$configuration' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.configuration.socialsignupconfiguration'), '$identities' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationidentitypolicy'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$socialLoginWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.socialloginworkflow'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$socialIdentityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.socialidentityqueries'), '$registrationDefaultRoles' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationdefaultroles'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog'), '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability')]);
        $services->set('calendify.core.module.accounts.social.socialsignup', SocialSignup::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.socialsignupworkflow'), '$identities' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationidentitypolicy'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$enabled' => $registration['accept_requests'], '$configuration' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.configuration.socialsignupconfiguration'), '$captcha' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CaptchaInterface::class)->nullOnInvalid()]);
    };
    $providerProofServices = static function (ContainerConfigurator $container, array $providers, array $apiProviders): void {
        $services = $container->services();
        $services->set('calendify.core.module.accounts.social.providerproofworkflow', ProviderProofWorkflow::class)->args(['$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$providerProofQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.providerproofqueries'), '$providerProofGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.providerproofguard'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog')]);
        $services->set('calendify.core.module.accounts.social.providerproofs', ProviderProofs::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.providerproofworkflow'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$providers' => $providers])->lazy();
        $services->alias(ProviderProofInterface::class, 'calendify.core.module.accounts.social.providerproofs')->public();
        $services->set('calendify.core.social.api_proofs', ProviderProofs::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.providerproofworkflow'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$providers' => $apiProviders]);
        $services->set('calendify.core.module.accounts.social.providerlinkworkflow', ProviderLinkWorkflow::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$providerProofQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.providerproofqueries'), '$socialIdentityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.socialidentityqueries'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$identityChangeQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.identitychangequeries'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog'), '$accountReauthentication' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.accountreauthentication')]);
        $services->set('calendify.core.module.accounts.social.linkedproviders', LinkedProviders::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.providerlinkworkflow'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$providers' => $providers])->lazy();
        $services->alias(LinkedProvidersInterface::class, 'calendify.core.module.accounts.social.linkedproviders')->public();
        $services->set('calendify.core.social.api_links', LinkedProviders::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.providerlinkworkflow'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$providers' => $apiProviders]);
    };
    $socialAuthentication = static function (ContainerConfigurator $container, array $config, array $registration) use ($socialSignup, $providerProofServices): void {
        if (!\class_exists(OAuth2PKCEClient::class)) {
            throw new InvalidInput('configuration.social_client_required', failureKind: FailureKind::Unavailable, failureCode: 'capability.unavailable');
        }
        $services = $container->services();
        $providers = [];
        $apiProviders = [];
        foreach ($config['providers'] ?? [] as $key => $provider) {
            $configuration = 'calendify.core.social.configuration.' . $key;
            $implementation = 'calendify.core.social.provider.' . $key;
            $services->set($configuration, SocialProviderConfiguration::class)->args(['$key' => $key, '$type' => SocialProviderType::from($provider['type']), '$clientId' => $provider['client_id'], '$clientSecret' => $provider['client_secret'], '$redirectUri' => $provider['redirect_uri'], '$graphVersion' => $provider['graph_version'], '$requestEmail' => $provider['request_email']]);
            $services->set($implementation, KnpSocialProvider::class)->args(['$configuration' => \Symfony\Component\DependencyInjection\Loader\Configurator\service($configuration), '$requests' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('request_stack'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$lifetimeSeconds' => $config['lifetime_seconds']]);
            $providers[] = \Symfony\Component\DependencyInjection\Loader\Configurator\service($implementation);
            if (\null !== $provider['api_redirect_uri']) {
                $services->set($configuration . '.api', SocialProviderConfiguration::class)->args([$provider['api_redirect_uri']])->factory([\Symfony\Component\DependencyInjection\Loader\Configurator\service($configuration), 'withRedirect']);
                $services->set($implementation . '.api', KnpSocialProvider::class)->args(['$configuration' => \Symfony\Component\DependencyInjection\Loader\Configurator\service($configuration . '.api'), '$requests' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('request_stack'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$lifetimeSeconds' => $config['lifetime_seconds'], '$http' => \null, '$context' => 'api']);
                $apiProviders[] = \Symfony\Component\DependencyInjection\Loader\Configurator\service($implementation . '.api');
            }
        }
        if ($config['signup']['enabled']) {
            $socialSignup($container, $config, $registration);
        }
        $services->set('calendify.core.module.accounts.social.socialauthentication', SocialAuthentication::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.socialloginworkflow'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$providers' => $providers, '$signup' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.socialsignup')->nullOnInvalid()])->lazy();
        $services->alias(SocialAuthenticationInterface::class, 'calendify.core.module.accounts.social.socialauthentication')->public();
        $services->set('calendify.core.social.api_authentication', SocialAuthentication::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.socialloginworkflow'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$providers' => $apiProviders, '$signup' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.social.socialsignup')->nullOnInvalid()]);
        $providerProofServices($container, $providers, $apiProviders);
    };
    foreach (['security_directory', 'limiter_key', 'dummy_hash'] as $name) {
        if ('' === $config[$name]) {
            throw new InvalidInput('configuration.account_security_required');
        }
    }
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    if ($config['password_recovery'] || $config['identity_changes'] || $config['registration']['enabled']) {
        $services->set('calendify.core.module.accounts.authentication.passwordblocklist', PasswordBlocklist::class);
    }
    if ($config['identity_changes'] || $config['registration']['enabled']) {
        $registration = $config['registration'];
        $services->set('calendify.core.module.accounts.registration.registrationpolicy', RegistrationPolicy::class)->args(['$blockedPasswords' => $registration['blocked_passwords'], '$enabled' => $registration['accept_requests'], '$allowedEmailHosts' => $registration['allowed_email_hosts'], '$blockedEmailHosts' => $registration['blocked_email_hosts'], '$blockedUsernameFragments' => $registration['blocked_username_fragments'], '$passwordCorpus' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.passwordblocklist'), '$contextWords' => $registration['context_words']]);
    }

    if ($config['captcha']['registration'] || $config['captcha']['password_reset']) {
        $services->set('calendify.core.module.accounts.authentication.localcaptchapresentation', LocalCaptchaPresentation::class);
        $services->alias(CaptchaPresentation::class, 'calendify.core.module.accounts.authentication.localcaptchapresentation')->public();
        $services->set('calendify.core.module.accounts.configuration.captchaconfiguration', CaptchaConfiguration::class)->args(['$registration' => $config['captcha']['registration'], '$passwordReset' => $config['captcha']['password_reset'], '$lifetimeSeconds' => $config['captcha']['lifetime_seconds']]);
        $services->set('calendify.captcha.directory', PrivateSecurityDirectory::class)->args(['$directory' => $config['security_directory'], '$excludedDirectories' => ['%kernel.project_dir%', '%kernel.cache_dir%', '%kernel.logs_dir%']]);
        $services->set('calendify.core.module.accounts.persistence.filecaptchastore', FileCaptchaStore::class)->args(['$directory' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.captcha.directory')]);
        $services->set('calendify.core.module.accounts.authentication.captcha', Captcha::class)->args(['$configuration' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.configuration.captchaconfiguration'), '$store' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.filecaptchastore'), '$presentation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CaptchaPresentation::class), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$key' => $config['limiter_key']])->lazy();
        $services->alias(CaptchaInterface::class, 'calendify.core.module.accounts.authentication.captcha')->public();
    }
    $services->set('calendify.core.account_limits', SecurityLimits::class)->args(['$directory' => $config['security_directory'], '$key' => $config['limiter_key'], '$limits' => $config['limits'] ?? [], '$excludedDirectories' => ['%kernel.project_dir%', '%kernel.cache_dir%', '%kernel.logs_dir%']]);
    $services->set('calendify.core.password_factory', PasswordHasherFactory::class)->args([['local' => ['algorithm' => 'auto']]]);
    $services->set('calendify.core.password_hasher', PasswordHasherInterface::class)->args(['local'])->factory([\Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.password_factory'), 'getPasswordHasher']);
    $services->set('calendify.core.module.accounts.authentication.loginworkflow', LoginWorkflow::class)->args(['$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog')]);
    $services->set('calendify.core.module.accounts.authentication.sessionworkflow', SessionWorkflow::class)->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$lifetimeSeconds' => $config['session_lifetime'], '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'), '$sessionAuthorities' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.sessionauthorities'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog')]);
    $services->set('calendify.core.module.accounts.authentication.login', Login::class)->args(['$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.loginworkflow'), '$hasher' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.password_hasher'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$dummyHash' => $config['dummy_hash']]);
    $services->set('calendify.core.module.accounts.authentication.sessions', Sessions::class)->args(['$login' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.login'), '$workflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.sessionworkflow'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$social' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(SocialAuthenticationInterface::class)->nullOnInvalid()])->lazy();
    $services->alias(NativeSessionsInterface::class, 'calendify.core.module.accounts.authentication.sessions')->public();
    $services->alias(SocialNativeSessionsInterface::class, 'calendify.core.module.accounts.authentication.sessions')->public();
    $providerProofServices($container, [], []);
    if ($config['social']['enabled']) {
        $socialAuthentication($container, $config['social'], $config['registration']);
    }
    $services->set('calendify.core.module.accounts.authentication.nativesessionwrites', NativeSessionWrites::class)->args(['$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount')])->lazy();
    $services->alias(GuardedSessionWritesInterface::class, 'calendify.core.module.accounts.authentication.nativesessionwrites')->public();
    if ($config['password_recovery']) {
        $services->set('calendify.core.module.accounts.authentication.passwordpolicy', PasswordPolicy::class)->args(['$blockedPasswords' => $config['registration']['blocked_passwords'], '$contextWords' => $config['registration']['context_words'], '$corpus' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.passwordblocklist')]);
        $services->set('calendify.core.module.accounts.authentication.passwordrecovery', PasswordRecovery::class)->args(['$hasher' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.password_hasher'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$passwords' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.passwordpolicy'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$delivery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(ConfirmationDelivery::class), '$captcha' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CaptchaInterface::class)->nullOnInvalid(), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$recoveryQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.recoveryqueries'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog'), '$accountReauthentication' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.accountreauthentication')])->lazy();
        $services->alias(PasswordRecoveryInterface::class, 'calendify.core.module.accounts.authentication.passwordrecovery')->public();
    }
    if ($config['identity_changes']) {
        $services->set('calendify.core.module.accounts.identity.identitychanges', IdentityChanges::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$policy' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.registration.registrationpolicy'), '$limits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.account_limits'), '$delivery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(ConfirmationDelivery::class), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$identityChangeQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.identitychangequeries'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountqueries'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog'), '$accountReauthentication' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.authentication.accountreauthentication')])->lazy();
        $services->alias(AccountIdentityInterface::class, 'calendify.core.module.accounts.identity.identitychanges')->public();
    }
    if ($config['registration']['enabled']) {
        $registrationServices($container, $config['registration']);
    }
};
