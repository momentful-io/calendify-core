<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/** Tests load the same ordinary area definitions; test-only aliases expose fixture subjects. */
final class FixtureServices
{
    public static function configure(ContainerBuilder $container): void
    {
        $directory = __DIR__ . '/../../../config/services/internal';
        $loader = new PhpFileLoader($container, new FileLocator($directory));
        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $loader->load($file);
        }
    }

    public static function id(string $classOrId): string
    {
        /** @var array<string,string>|null $ids */
        static $ids = null;
        $ids ??= require __DIR__ . '/FixtureServiceIds.php';

        return $ids[$classOrId] ?? $classOrId;
    }

    /** Original fixture call signatures only; these never define a production service.
     * @param class-string $class
     *
     * @return array<string,string>
     */
    public static function arguments(string $class): array
    {
        /** @var array<class-string,array<string,string>>|null $arguments */
        static $arguments = null;
        $arguments ??= require __DIR__ . '/FixtureConstructorArguments.php';

        return $arguments[$class] ?? [];
    }

    public static function testAliases(ContainerBuilder $container): void
    {
        foreach (require __DIR__ . '/FixtureServiceIds.php' as $class => $id) {
            if ($container->hasDefinition($id) && !$container->has($class)) {
                $container->setAlias($class, $id)->setPublic(true);
            }
        }
    }
}
