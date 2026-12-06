<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EntryType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\ProgrammeType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use WeakMap;

/** Synthetic composition metadata only. Product services never consult this fixture index. */
final class FixturePolicies
{
    /** @var WeakMap<Connection,array<string,mixed>>|null */
    private static ?WeakMap $values = null;

    /** @param array<string,mixed> $values */
    public static function configure(Connection $connection, array $values): void
    {
        self::$values ??= new WeakMap();
        $current = self::get($connection);
        if (isset($values['capabilities'], $current['capabilities'])
            && $values['capabilities'] != $current['capabilities']) {
            throw new InvalidArgumentException('configuration.conflicting_capabilities');
        }
        self::$values[$connection] = array_replace($current, $values);
        InjectedServices::forget($connection);
    }

    /** @return array<string,mixed> */
    public static function get(Connection $connection): array
    {
        self::$values ??= new WeakMap();
        if (isset(self::$values[$connection])) {
            return self::$values[$connection];
        }
        // Directly composed DBAL test fixtures carry their explicit synthetic policy input
        // at the fixture boundary while the production connection carries only driver settings.
        /** @var array<string,mixed> $parameters Synthetic input only, outside the production DBAL contract. */
        $parameters = $connection->getParams();

        return self::$values[$connection] = [
            'capabilities' => null,
            'originalStorage' => null,
            'originalPrivacyStorage' => null,
            'inheritanceScope' => InheritanceScope::SamePublisher,
            'hasher' => (new PasswordHasherFactory(['local' => ['algorithm' => 'auto', 'cost' => 4]],
            ))->getPasswordHasher('local'),
            'clock' => new MockClock('2026-10-25T12:00:00+00:00'),
            'providers' => RuleRegistry::builtins(),
            'types' => new TypeRegistry(
                [
                    new EventType(),
                    new CalendarType(),
                    new ScheduleType(),
                    new SessionType(),
                    new ProgrammeType(),
                    new EntryType(),
                ],
            ),
            'roleRules' => $parameters['calendify_role_rules'] ?? new SyntheticRoleRules(),
            'readPolicy' => $parameters['calendify_read_policy'] ?? new ReadPolicy(),
            'classificationMode' => $parameters['calendify_classification_cache'] ?? ClassificationCacheMode::OnWrite,
            'retentionPolicy' => $parameters['calendify_retention_policy'] ?? new RetentionPolicy(),
            'operationLogger' => $parameters['calendify_operation_logger'] ?? new NullLogger(),
        ];
    }

    public static function roles(Connection $connection): RoleRules
    {
        return self::get($connection)['roleRules'];
    }

    public static function availability(Connection $connection): OperationAvailability
    {
        $policy = self::get($connection);

        return new OperationAvailability(self::capabilities($connection), $policy['types']);
    }

    public static function capabilities(Connection $connection): CoreCapabilities
    {
        return self::get($connection)['capabilities'] ?? new CoreCapabilities();
    }
}
