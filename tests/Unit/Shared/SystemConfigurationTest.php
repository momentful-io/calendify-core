<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Api\Operations\SystemConfigurationInterface;
use Calendify\Core\Module\Operations\Configuration\ApiPolicy;
use Calendify\Core\Module\Operations\Console\ConfigurationCommand;
use Calendify\Core\Module\Operations\SystemConfiguration;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Shared\PolicyConfiguration;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class SystemConfigurationTest extends TestCase
{
    public function testQuotaDefaultsAndInvalidValuesUseTheActualBundleDefinition(): void
    {
        self::assertSame(['max_collections_per_publisher' => 1000, 'max_members_per_collection' => 100000],
            (new SystemConfiguration(PolicyConfiguration::core()))->inspect()['quotas']);
        foreach (['max_collections_per_publisher', 'max_members_per_collection'] as $key) {
            foreach ([0, -1, 'invalid'] as $value) {
                try {
                    PolicyConfiguration::core(['quotas' => [$key => $value]]);
                    self::fail('Invalid quota accepted.');
                } catch (InvalidConfigurationException $failure) {
                    self::assertStringContainsString($key, $failure->getMessage());
                }
            }
        }
    }

    public function testActualBundleDefaultsAreAvailableWithoutDatabasePrivateStorageOrApi(): void
    {
        $policy = (new SystemConfiguration(PolicyConfiguration::core()))->inspect();
        self::assertSame(['audit_days' => 30, 'backup_days' => 30], $policy['retention']);
        self::assertFalse($policy['accounts']['enabled']);
        self::assertFalse($policy['accounts']['social']['signup_enabled']);
        self::assertSame('defer', $policy['accounts']['social']['signup_email_policy']);
        self::assertSame([], $policy['accounts']['social']['providers']);
        self::assertNull($policy['api']);
        self::assertStringNotContainsString('private-database', json_encode($policy, \JSON_THROW_ON_ERROR));
    }

    public function testConfiguredStrictAndPerProviderDeferredSignupAndIndependentZeroRetentionAreReportedWithoutSecrets(
    ): void {
        $core = PolicyConfiguration::core([
            'retention' => ['audit_days' => 0, 'backup_days' => 42],
            'accounts' => [
                'enabled' => true,
                'registration' => ['enabled' => true],
                'limits' => ['login-account' => 9],
                'security_directory' => '/invented-private-location',
                'limiter_key' => 'invented-sensitive-limiter',
                'social' => [
                    'enabled' => true,
                    'signup' => ['enabled' => true, 'email_policy' => 'require_verified'],
                    'providers' => [
                        'stable-google' => [
                            'type' => 'google',
                            'client_id' => 'invented-client-id',
                            'client_secret' => 'invented-client-secret',
                            'redirect_uri' => 'https://invented.example.invalid/private-callback',
                            'api_redirect_uri' => 'https://invented.example.invalid/private-api-callback',
                            'request_email' => true,
                            'signup_email_policy' => 'defer',
                        ],
                    ],
                ],
            ],
        ]);
        $policy = (new SystemConfiguration($core, new ApiPolicy(true, true, ['api-address' => 11])))->inspect();
        self::assertSame(['audit_days' => 0, 'backup_days' => 42], $policy['retention']);
        self::assertTrue($policy['accounts']['social']['signup_enabled']);
        self::assertSame('require_verified', $policy['accounts']['social']['signup_email_policy']);
        self::assertSame(
            [
                'type' => 'google',
                'request_email' => true,
                'signup_email_policy' => 'defer',
                'api_callback_configured' => true,
            ],
            $policy['accounts']['social']['providers']['stable-google'],
        );
        self::assertSame(['limit' => 9, 'interval' => '15 minutes'], $policy['accounts']['rates']['login-account']);
        self::assertSame(['limit' => 11, 'interval' => '1 minute'], $policy['api']['rates']['api-address']);
        $encoded = json_encode($policy, \JSON_THROW_ON_ERROR);
        foreach (
            [
                'private-database',
                'invented-private-location',
                'invented-sensitive-limiter',
                'invented-client-id',
                'invented-client-secret',
                'private-callback',
                'private-api-callback',
            ] as $secret
        ) {
            self::assertStringNotContainsString($secret, $encoded);
        }
        $zeroBackup = (new SystemConfiguration(
            PolicyConfiguration::core(['retention' => ['audit_days' => 27, 'backup_days' => 0]]),
        ))->inspect();
        self::assertSame(['audit_days' => 27, 'backup_days' => 0], $zeroBackup['retention']);
    }

    public function testClosedRegistrationAndDisabledApiDoNotReportEnabledAdmission(): void
    {
        $core = PolicyConfiguration::core([
            'accounts' => [
                'enabled' => true,
                'registration' => ['enabled' => true, 'accept_requests' => false],
                'social' => ['enabled' => true, 'signup' => ['enabled' => true]],
            ],
        ]);
        $policy = (new SystemConfiguration($core, new ApiPolicy(false, true)))->inspect();
        self::assertFalse($policy['accounts']['registration']);
        self::assertTrue($policy['accounts']['social']['enabled']);
        self::assertFalse($policy['accounts']['social']['signup_enabled']);
        self::assertFalse($policy['api']['human_sessions']);
    }

    public function testRealConsoleApplicationAcceptsShowValidateAndRejectsMutation(): void
    {
        $operation = new SystemConfiguration(PolicyConfiguration::core());
        $command = new ConfigurationCommand($operation, new NullLogger());
        $application = new Application();
        $application->addCommand($command);
        $tester = new CommandTester($application->find('calendify:configuration'));
        self::assertSame(0, $tester->execute([]));
        self::assertSame($operation->inspect(), json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame(0, $tester->execute(['operation' => 'validate']));
        self::assertSame(
            [
                'status' => 'configuration.valid',
                'scope' => 'recognized_effective_policy',
                'schema' => 'calendify.installation-policy/1',
            ],
            json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR),
        );
        self::assertSame(2, $tester->execute(['operation' => 'set']));
        self::assertSame('{"code":"configuration.invalid_operation"}', trim($tester->getDisplay()));
    }

    public function testFeaturePoliciesShowConfiguredMetadataWithoutDiscoveryCriteriaOrNotificationText(): void
    {
        $core = PolicyConfiguration::core([
            'exports' => ['enabled' => true],
            'recurrence' => [
                'frequencies' => ['DAILY', 'WEEKLY'],
                'by_type' => ['calendify.calendar' => ['DAILY'], 'calendify.schedule' => []],
            ],
            'discovery_sections' => [
                [
                    'key' => 'selected',
                    'provider' => 'recent',
                    'enabled' => false,
                    'page_size' => 17,
                    'titles' => ['en' => 'private-discovery-label'],
                    'filters' => ['text' => 'private-discovery-query'],
                ],
            ],
            'foreground_notifications' => [
                'enabled' => true,
                'reminder_minutes' => 7,
                'system_messages' => ['maintenance' => ['en' => 'private-notification-text']],
            ],
        ]);
        $policy = (new SystemConfiguration($core))->inspect();
        self::assertSame(['enabled' => true], $policy['exports']);
        self::assertSame(
            [
                'frequencies' => ['DAILY', 'WEEKLY'],
                'by_type' => ['calendify.calendar' => ['DAILY'], 'calendify.schedule' => []],
            ],
            $policy['recurrence'],
        );
        self::assertSame(
            [
                [
                    'key' => 'selected',
                    'provider' => 'calendify.recent',
                    'enabled' => false,
                    'page_size' => 17,
                    'filter_count' => 1,
                ],
            ],
            $policy['discovery_sections'],
        );
        self::assertSame(['enabled' => true, 'reminder_minutes' => 7, 'system_message_count' => 1],
            $policy['foreground_notifications']);
        foreach (
            [
                'private-discovery-label',
                'private-discovery-query',
                'private-notification-text',
                'private-database',
            ] as $private
        ) {
            self::assertStringNotContainsString($private, json_encode($policy, \JSON_THROW_ON_ERROR));
        }
    }

    public function testInspectorAndInstalledRegistryUseTheSameRecurrencePolicyValidation(): void
    {
        foreach (
            [
                ['frequencies' => ['HOURLY']],
                ['frequencies' => ['DAILY', 'DAILY']],
                ['by_type' => ['not_namespaced' => ['DAILY']]],
            ] as $input
        ) {
            $core = PolicyConfiguration::core(['recurrence' => $input]);
            foreach (
                [
                    fn() => new SystemConfiguration($core),
                    fn() => new TypeRegistry([], $core['recurrence']['frequencies'], $core['recurrence']['by_type']),
                ] as $operation
            ) {
                try {
                    $operation();
                    self::fail('Unsupported recurrence policy must refuse consistently.');
                } catch (InvalidArgumentException $failure) {
                    self::assertSame('time.invalid_recurrence_configuration', $failure->getMessage());
                }
            }
        }
    }

    public function testUnknownRateNameIsRejectedByActualBundleDefinitionBeforeLazyServices(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('security.invalid_limit');
        PolicyConfiguration::core(['accounts' => ['limits' => ['login-adress' => 3]]]);
    }

    public function testClientIssuanceHasNoImplicitLifetimeAndReportsExplicitPolicy(): void
    {
        self::assertSame(['enabled' => false],
            (new SystemConfiguration(PolicyConfiguration::core()))->inspect()['client_credentials']);
        $core = PolicyConfiguration::core(
            ['client_credentials' => ['enabled' => true, 'maximum_lifetime_seconds' => 3600]],
        );
        self::assertSame(['enabled' => true, 'maximum_lifetime_seconds' => 3600],
            (new SystemConfiguration($core))->inspect()['client_credentials']);
        foreach (
            [
                ['enabled' => true],
                ['enabled' => true, 'maximum_lifetime_seconds' => 0],
                ['enabled' => true, 'maximum_lifetime_seconds' => -1],
            ] as $configuration
        ) {
            try {
                PolicyConfiguration::core(['client_credentials' => $configuration]);
                self::fail('credential.invalid_configuration_accepted');
            } catch (InvalidConfigurationException $failure) {
                self::assertStringContainsString('client_credentials', $failure->getMessage());
            }
        }
    }

    public function testUnexpectedFailureCannotPrintOrLogConfigurationValues(): void
    {
        $operation = $this->createMock(SystemConfigurationInterface::class);
        $operation
            ->expects(self::once())->method('inspect')->willThrowException(
                new RuntimeException('invented-private-endpoint'),
            );
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())->method('warning')->with(
                'configuration.inspection_failed',
                ['failure_class' => RuntimeException::class],
            );
        $tester = new CommandTester(new ConfigurationCommand($operation, $logger));
        self::assertSame(1, $tester->execute([]));
        self::assertSame('{"code":"configuration.inspection_failed"}', trim($tester->getDisplay()));
    }
}
