<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryCandidate;
use Calendify\Core\Integration\Contract\Media\OriginalPrivacyStorage;
use Calendify\Core\Integration\Contract\Media\OriginalStorage;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Catalogue\Read\CatalogueOccurrences;
use Calendify\Core\Module\Catalogue\Read\CataloguePresentation;
use Calendify\Core\Module\Catalogue\Read\CatalogueReader;
use Calendify\Core\Module\Catalogue\Read\NativeCatalogueSearch;
use Calendify\Core\Module\Catalogue\Read\OwnedEntryCatalogue;
use Calendify\Core\Module\Personal\Read\PersonalOccurrences;
use Calendify\Core\Module\Personal\Read\PersonalPageProjection;
use Calendify\Core\Module\Personal\Read\PersonalStreamReader;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Closure;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use WeakMap;
use WeakReference;

/** Test composition reuses the real area wiring; it does not duplicate collaborator construction. */
final class InjectedServices
{
    /** @var WeakMap<Connection,WeakReference<ContainerBuilder>>|null */
    private static ?WeakMap $containers = null;
    /** @var WeakMap<object,ContainerBuilder>|null Fixture subjects retain their own composition. */
    private static ?WeakMap $owners = null;

    public static function personalStream(
        PersonalOccurrences $temporal,
        TypeRegistry $types,
        SignedReadCursor $cursors,
        int $maxWindowDays = 366,
        ?ContainerBuilder $container = null,
    ): PersonalStreamReader {
        $container ??= self::$owners[$temporal] ?? throw new LogicException('test.explicit_container_required');
        $projection = self::make(
            PersonalPageProjection::class,
            ['types' => $types, 'cursors' => $cursors],
            $container,
        );
        $reader = new PersonalStreamReader($temporal, $projection, $cursors, new ReadLimits($maxWindowDays));
        self::$owners ??= new WeakMap();
        self::$owners[$reader] = $container;

        return $reader;
    }

    /** @template T of object
     * @param class-string<T> $class
     * @param array<array-key,mixed> $arguments Explicit original operation configuration from a synthetic fixture
     *
     * @return T
     */
    public static function make(string $class, array $arguments, ?ContainerBuilder $container = null): object
    {
        $injected = FixtureServices::arguments($class);
        $constructor = (new ReflectionClass($class))->getConstructor();
        // Fail at once when a moved class silently loses a mapped constructor argument.
        $unknown = array_diff(
            array_keys($injected),
            array_map(
                static fn(ReflectionParameter $parameter): string => '$' . $parameter->getName(),
                $constructor?->getParameters() ?? [],
            ),
        );
        if ([] !== $unknown) {
            throw new LogicException('fixture.unknown_injected_argument: ' . $class . ' ' . implode(', ', $unknown));
        }
        $original = array_values(
            array_filter(
                $constructor?->getParameters() ?? [],
                static fn(ReflectionParameter $parameter): bool => !isset($injected['$' . $parameter->getName()]),
            ),
        );
        $named = [];
        $providedConfiguration = [];
        $connection = null;
        $hasConnection = array_any($original, static function (ReflectionParameter $parameter): bool {
            $type = $parameter->getType();

            return $type instanceof ReflectionNamedType && !$type->isBuiltin()
                && is_a(
                    $type->getName(),
                    Connection::class,
                    true,
                );
        });
        $position = 0;
        foreach ($arguments as $name => $value) {
            if ($value instanceof OriginalStorage) {
                $providedConfiguration['originalStorage'] = $value;
                if ($value instanceof OriginalPrivacyStorage) {
                    $providedConfiguration['originalPrivacyStorage'] = $value;
                }
            }
            $policyKey = match (true) {
                $value instanceof TypeRegistry => 'types',
                $value instanceof RuleRegistry => 'providers',
                $value instanceof ClockInterface => 'clock',
                $value instanceof InheritanceScope => 'inheritanceScope',
                $value instanceof PasswordHasherInterface => 'hasher',
                default => null,
            };
            if (null !== $policyKey) {
                $providedConfiguration[$policyKey] = $value;
                $required = array_any($original, static function (ReflectionParameter $parameter) use ($value): bool {
                    $type = $parameter->getType();

                    return $type instanceof ReflectionNamedType && !$type->isBuiltin()
                        && is_a(
                            $value,
                            $type->getName(),
                        );
                });
                if (!$required) {
                    continue;
                }
            }

            if ($value instanceof Connection && !$hasConnection) {
                $connection = $value;
                continue;
            }
            if (\is_int($name)) {
                $name = ($original[$position++] ?? throw new LogicException(
                    'test.invalid_constructor_arguments',
                ))->getName();
            }
            $named[$name] = $value;
            if (null === $container && is_object($value) && null !== self::$owners && isset(self::$owners[$value])) {
                $container = self::$owners[$value];
            }
            if ($value instanceof Connection) {
                $connection = $value;
            }
        }
        if (null === $connection && null !== $container) {
            $connection = $container->get('calendify.core.connection');
        }
        if (!$connection instanceof Connection) {
            throw new LogicException('test.explicit_connection_required');
        }
        $policy = FixturePolicies::get($connection);
        $overrides = [];
        foreach ($providedConfiguration as $key => $value) {
            if ($policy[$key] !== $value) {
                $overrides[$key] = $value;
            }
        }
        if ([] !== $overrides) {
            FixturePolicies::configure($connection, $overrides);
            $container = null;
        }
        if (null !== $container) {
            $ids = [
                'clock' => 'calendify.core.clock',
                'hasher' => 'calendify.core.password_hasher',
                'types' => TypeRegistry::class,
                'providers' => RuleRegistry::class,
                'inheritanceScope' => InheritanceScope::class,
                'originalStorage' => OriginalStorage::class,
                'originalPrivacyStorage' => OriginalPrivacyStorage::class,
            ];
            foreach ($providedConfiguration as $key => $value) {
                $id = FixtureServices::id($ids[$key]);
                if (!$container->initialized($id) || $container->get($id) !== $value) {
                    $container = null;
                    break;
                }
            }
        }
        $container ??= self::forConnection($connection);
        foreach ($injected as $name => $id) {
            $named[ltrim($name, '$')] = $container->get(FixtureServices::id($id));
        }

        $subject = new $class(...$named);
        self::$owners ??= new WeakMap();
        self::$owners[$subject] = $container;

        return $subject;
    }

    /** Fixtures retain this container for their own lifetime; the weak index retains neither connection nor container. */
    public static function forConnection(Connection $connection): ContainerBuilder
    {
        self::$containers ??= new WeakMap();
        $current = (self::$containers[$connection] ?? null)?->get();
        if ($current instanceof ContainerBuilder) {
            return $current;
        }
        $container = new ContainerBuilder();
        $container->register('calendify.core.connection', Connection::class)->setSynthetic(true)->setPublic(true);
        $container->set('calendify.core.connection', $connection);
        $policy = FixturePolicies::get($connection);
        foreach (
            [
                TypeRegistry::class => $policy['types'],
                RuleRegistry::class => $policy['providers'],
                'calendify.core.clock' => $policy['clock'],
                'calendify.core.password_hasher' => $policy['hasher'],
                InheritanceScope::class => $policy['inheritanceScope'],
                ReadPolicy::class => $policy['readPolicy'],
                'calendify.core.api.temporal.configuration.readlimits' => new ReadLimits(),
                ClassificationCacheMode::class => $policy['classificationMode'],
                RetentionPolicy::class => $policy['retentionPolicy'],
                RoleRules::class => $policy['roleRules'],
                JsonFileLogger::class => $policy['operationLogger'],
                'calendify.core.operation_availability' => FixturePolicies::availability($connection),
            ] as $id => $value
        ) {
            $id = FixtureServices::id($id);
            $container->register($id, $value::class)->setSynthetic(true)->setPublic(true);
            $container->set($id, $value);
        }
        foreach (
            [
                OriginalStorage::class => $policy['originalStorage'],
                OriginalPrivacyStorage::class => $policy['originalPrivacyStorage'],
            ] as $id => $value
        ) {
            $container->register($id, $id)->setSynthetic(true)->setPublic(true);
            if (null !== $value) {
                $container->set($id, $value);
            }
        }
        FixtureServices::configure($container);
        $container->getDefinition('calendify.core.operation_scope')->setPublic(true);
        $container->getDefinition('calendify.core.period_batch')->setPublic(true);
        foreach ($container->getDefinitions() as $definition) {
            $definition->setPublic(true);
        }
        FixtureServices::testAliases($container);
        $container->compile();
        self::$containers[$connection] = WeakReference::create($container);

        return $container;
    }

    /** The four existing stateless collaborators share this fixture reader's explicit cursor and policy.
     * @param (Closure(list<DiscoveryCandidate>):array<array-key,mixed>)|null $permutation
     * @param array{languages:?non-empty-list<string>,startable:?bool,upcoming:bool,excluded:array<string,true>}|null       $discovery
     * @param array{source:Identity,kind:?string,incoming:bool}|null                              $relation
     */
    public static function catalogue(
        Connection $connection,
        TypeRegistry $types,
        SignedReadCursor $cursors,
        RuleRegistry $rules,
        bool $mainConsistency = true,
        ?string $sectionContext = null,
        ?Closure $permutation = null,
        ?ClockInterface $clock = null,
        ?array $discovery = null,
        ?array $relation = null,
        int $totalCap = 1000,
        ?ContainerBuilder $container = null,
    ): CatalogueReader {
        $container ??= self::forConnection($connection);
        $common = ['connection' => $connection, 'types' => $types];
        if (null !== $clock) {
            $common['clock'] = $clock;
        }
        $presentation = self::make(
            CataloguePresentation::class,
            $common + ['mainConsistency' => $mainConsistency],
            $container,
        );
        $nativeSearch = self::make(
            NativeCatalogueSearch::class,
            $common + [
                'presentation' => $presentation,
                'cursors' => $cursors,
                'mainConsistency' => $mainConsistency,
                'totalCap' => $totalCap,
            ],
            $container,
        );
        $ownedEntries = self::make(
            OwnedEntryCatalogue::class,
            $common + [
                'presentation' => $presentation,
                'cursors' => $cursors,
                'mainConsistency' => $mainConsistency,
                'totalCap' => $totalCap,
            ],
            $container,
        );
        $occurrenceProjection = self::make(CatalogueOccurrences::class, $common + ['cursors' => $cursors], $container);

        return self::make(
            CatalogueReader::class,
            $common + [
                'presentation' => $presentation,
                'nativeSearch' => $nativeSearch,
                'ownedEntries' => $ownedEntries,
                'occurrenceProjection' => $occurrenceProjection,
                'cursors' => $cursors,
                'rules' => $rules,
                'mainConsistency' => $mainConsistency,
                'sectionContext' => $sectionContext,
                'permutation' => $permutation,
                'discovery' => $discovery,
                'relation' => $relation,
                'totalCap' => $totalCap,
            ],
            $container,
        );
    }

    public static function forget(Connection $connection): void
    {
        if (null !== self::$containers) {
            unset(self::$containers[$connection]);
        }
    }

    /** @template T of object
     * @param class-string<T> $class
     *
     * @return T
     */
    public static function service(Connection $connection, string $class, ?string $id = null): object
    {
        $container = self::forConnection($connection);
        $service = $container->get(FixtureServices::id($id ?? $class));
        if (!$service instanceof $class) {
            throw new LogicException('test.unexpected_service_type');
        }
        self::$owners ??= new WeakMap();
        self::$owners[$service] = $container;

        return $service;
    }
}
