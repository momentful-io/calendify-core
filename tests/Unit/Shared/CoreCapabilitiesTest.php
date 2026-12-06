<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\ProgrammeType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Accounts\Registration\RegistrationWorkflow;
use Calendify\Core\Module\Accounts\Social\SocialLoginWorkflow;
use Calendify\Core\Module\Operations\SystemConfiguration;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices as ImportFactory;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\PolicyConfiguration;
use Doctrine\DBAL\DriverManager;
use DomainException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CoreCapabilitiesTest extends TestCase
{
    public function testStandaloneImportFactoryBindsAndInheritsLimitsWithoutAnEarlierCoreFactory(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql']);
        $clock = new MockClock('2026-11-04T12:00:00Z');
        $types = [new CalendarType()];
        $factory = new ImportFactory();
        $factory->create(
            $connection,
            $clock,
            $types,
            configuration: new CoreConfiguration(
                capabilities: new CoreCapabilities(globalCollectionCreation: false),
            ),
        );
        self::assertFalse(FixturePolicies::availability($connection)->allows('collection.create'));
        $factory->create($connection, $clock, $types);
        new CoreFactory($connection, $clock);
        self::assertFalse(FixturePolicies::availability($connection)->allows('collection.create'));
        $this->expectExceptionMessage('configuration.conflicting_capabilities');
        $factory->create(
            $connection,
            $clock,
            $types,
            configuration: new CoreConfiguration(
                capabilities: new CoreCapabilities(),
            ),
        );
    }

    public function testLimitsPreserveContextualTypesAndTheirSharedPublishGrant(): void
    {
        $types = array_map(static fn($provider): TypeDefinition => $provider->describe(),
            [new CalendarType(), new ProgrammeType(), new ScheduleType(), new SessionType()]);
        self::assertSame([], (new CoreCapabilities())->restrictions($types));
        $limits = new CoreCapabilities(
            directory: false,
            globalCollectionCreation: false,
            globalCollectionManagement: false,
            independentContentCreation: false,
            programmeStarts: false,
        );
        $disabled = $limits->restrictions($types);
        foreach (
            [
                'catalogue.read',
                'discovery.read',
                'collection.create',
                'programme.create',
                'calendar.manage',
                'programme.manage',
                'calendify.calendar.subscribe',
                'programme.start',
                'publisher.create',
            ] as $key
        ) {
            self::assertArrayHasKey($key, $disabled);
        }
        foreach (
            [
                'schedule.create_for_event',
                'schedule.manage',
                'collection.publish',
                'session.create_in_schedule',
                'session.manage',
                'session.publish',
                'publication.read',
                'publication.read_private',
            ] as $key
        ) {
            self::assertArrayNotHasKey($key, $disabled);
        }
    }

    public function testIndependentGraphsCanUseDifferentPoliciesOnTheSameConnection(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql']);
        $types = new TypeRegistry([new CalendarType()]);
        $restricted = new OperationAvailability(new CoreCapabilities(globalCollectionCreation: false), $types);
        $ordinary = new OperationAvailability(new CoreCapabilities(), $types);
        self::assertFalse($restricted->allows('collection.create'));
        self::assertTrue($ordinary->allows('collection.create'));
        self::assertFalse($connection->isConnected());
    }

    public function testDisabledAccountAdmissionsFailBeforeAnyDatabaseOrProviderOperation(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql']);
        FixturePolicies::configure(
            $connection,
            ['capabilities' => new CoreCapabilities(registration: false, socialLogin: false)],
        );
        self::assertFalse(InjectedServices::make(SocialLoginWorkflow::class, [$connection])->loginAvailable());
        foreach (
            [
                fn() => InjectedServices::make(RegistrationWorkflow::class, [$connection])->assertAvailable(),
                fn() => InjectedServices::make(SocialLoginWorkflow::class, [$connection])->assertLoginAvailable(),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('Disabled admission succeeded.');
            } catch (DomainException $failure) {
                self::assertSame('capability.unavailable', $failure->getMessage());
            }
        }
    }

    public function testInspectionUsesActualCapabilitiesRatherThanEnabledAccountConfiguration(): void
    {
        $config = PolicyConfiguration::core(
            [
                'accounts' => [
                    'enabled' => true,
                    'registration' => ['enabled' => true],
                    'social' => ['enabled' => true, 'signup' => ['enabled' => true]],
                ],
            ],
        );
        $limits = new CoreCapabilities(registration: false, socialLogin: false);
        $policy = (new SystemConfiguration($config, capabilities: $limits))->inspect();
        self::assertSame(get_object_vars($limits), $policy['capabilities']);
        self::assertFalse($policy['accounts']['registration']);
        self::assertFalse($policy['accounts']['social']['enabled']);
        self::assertFalse($policy['accounts']['social']['signup_enabled']);
    }
}
