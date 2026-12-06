<?php

declare(strict_types=1);

namespace Calendify\Core;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/** Symfony bundle of Calendify Core: configuration schema (config/definition.php) and services (config/services.php). */
final class CalendifyCoreBundle extends AbstractBundle
{
    protected string $extensionAlias = 'calendify_core';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container
            ->registerForAutoconfiguration(Extension\Contract\Import\ContentImporter::class)->addTag(
                'calendify.importer',
            );
        $container
            ->registerForAutoconfiguration(Extension\Contract\Export\PublicationFormatter::class)->addTag(
                'calendify.export_formatter',
            );
    }

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        (require \dirname(__DIR__) . '/config/definition.php')($definition);
    }

    public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        Shared\DependencyInjection\ApiWiring::prependExtension($configurator, $container);
    }

    /**
     * Service definitions live in config/services/; config/services.php loads them in a fixed order.
     *
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        (require \dirname(__DIR__) . '/config/services.php')($config, $container, $builder);
    }
}
