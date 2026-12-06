<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Calendify\Core\CalendifyCoreBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** A real mixed host with an intentionally absent database DSN. */
final class HostIsolationKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $root, private readonly bool $apiEnabled)
    {
        parent::__construct('host_isolation_' . substr(hash('sha256', $root), 0, 12), false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new ApiPlatformBundle();
        yield new CalendifyCoreBundle();
    }

    public function getProjectDir(): string
    {
        return $this->root;
    }

    public function getCacheDir(): string
    {
        return $this->root . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->root . '/logs';
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'api_platform');
        $routes->add('api_genid', '/host-identities/{id}')->controller(HostPlainController::class);
        $routes->add('api_doc', '/host-documentation')->controller(HostPlainController::class);
        $routes->import('.', 'calendify_api');
        $routes->add('host_plain', '/api/v1/host-plain')->controller(HostPlainController::class);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework',
            [
                'secret' => 'synthetic-host-isolation',
                'test' => true,
                'serializer' => ['enabled' => true],
                'property_info' => ['enabled' => true],
                'property_access' => ['enabled' => true],
                'validation' => ['enabled' => true],
            ],
        );
        $container->extension('security', ['firewalls' => ['host' => ['security' => false]]]);
        $container->extension('api_platform',
            [
                'mapping' => ['paths' => [__DIR__ . '/HostApi']],
                'formats' => ['json' => ['application/json']],
                'patch_formats' => ['json' => ['application/merge-patch+json']],
                'enable_swagger_ui' => false,
                'enable_re_doc' => false,
            ],
        );
        $pair = sodium_crypto_sign_seed_keypair(str_repeat('h', 32));
        $container->extension('calendify_core', [
            'database_url' => '%env(CALENDIFY_UNREQUESTED_DATABASE)%',
            'api' => [
                'enabled' => $this->apiEnabled,
                'security_directory' => $this->root . '/security',
                'limiter_key' => str_repeat('synthetic-host-', 4),
                'issuer' => 'https://host.example.invalid',
                'audience' => 'host-isolation',
                'current_key_id' => 'synthetic',
                'signing_key' => sodium_crypto_sign_secretkey($pair),
                'public_keys' => ['synthetic' => sodium_crypto_sign_publickey($pair)],
            ],
        ]);
        $services = $container->services();
        $services->set(HostApi\HostProvider::class)->autowire()->autoconfigure();
        $services->set(HostPlainController::class)->autowire()->autoconfigure()->public();
        $services->alias('synthetic.openapi', 'api_platform.openapi.factory')->public();
        $services->alias('synthetic.metadata', 'api_platform.metadata.resource.metadata_collection_factory')->public();
    }
}
