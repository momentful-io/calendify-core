<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\DependencyInjection;

use Calendify\Core\Shared\Security\RateLimitPolicy;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Configuration schema and API Platform resource mapping of the optional HTTP API; its services are in config/services/api.php. */
final class ApiWiring
{
    public static function configure(NodeBuilder $root): void
    {
        $root = $root->arrayNode('api')->canBeEnabled()->children();
        $root->booleanNode('human_sessions')->defaultFalse()->end();
        $root->scalarNode('prefix')->defaultValue('/api/v1')->cannotBeEmpty()->end();
        foreach (
            [
                'security_directory',
                'limiter_key',
                'issuer',
                'audience',
                'current_key_id',
                'signing_key',
            ] as $name
        ) {
            $root->scalarNode($name)->defaultValue('')->end();
        }
        $root->arrayNode('public_keys')->defaultValue([])->useAttributeAsKey('id')->scalarPrototype()->end()->end();
        $root
            ->arrayNode('limits')->normalizeKeys(false)->useAttributeAsKey('name')->integerPrototype()->min(1)->max(
                10000000,
            )->end()->validate()->ifTrue(
                static fn(array $values): bool => [] !== array_diff_key($values, (new RateLimitPolicy())->entries()),
            )->thenInvalid('Unknown rate-limit key for the enabled account/API capability [security.invalid_limit].')->end()
            ->end();
        $root->end();
    }

    public static function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if ($container->hasExtension('api_platform')) {
            $configurator->extension(
                'api_platform',
                ['mapping' => ['paths' => require \dirname(__DIR__, 3) . '/config/api_resources.php']],
            );
        }
    }
}
