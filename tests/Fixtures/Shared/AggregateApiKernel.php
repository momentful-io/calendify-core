<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\CalendifyCoreBundle;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** Real routing/serialization/Core SQL. Synthetic token storage isolates transport tests from JWT tests. */
final class AggregateApiKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(
        private readonly string $root,
        private readonly RoleRules $rules,
        private readonly int $totalCap = 1000,
        private readonly bool $personalStream = false,
    ) {
        parent::__construct('test_aggregate_' . substr(hash('sha256', $root), 0, 12), false);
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
        return $this->root . '/project';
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
        $routes->import('.', 'calendify_api');
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension(
            'framework',
            [
                'secret' => 'synthetic-aggregate-http',
                'test' => true,
                'http_method_override' => false,
                'serializer' => ['enabled' => true],
                'property_info' => ['enabled' => true],
                'property_access' => ['enabled' => true],
                'validation' => ['enabled' => true],
            ],
        );
        $container->extension('security', ['firewalls' => ['synthetic_transport' => ['security' => false]]]);
        $container->extension(
            'api_platform',
            [
                'formats' => ['json' => ['application/json'], 'xml' => ['application/xml', 'text/xml']],
                'enable_swagger_ui' => false,
                'enable_re_doc' => false,
                'defaults' => ['stateless' => true],
            ],
        );
        $container->extension('calendify_core', [
            'database_url' => 'mysql://root@127.0.0.1:3306/calendify_test_' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
            'catalogue_total_cap' => $this->totalCap,
            'calendar_reader' => ['enabled' => true, 'cursor_key' => str_repeat('synthetic-rest-cursor-', 2)],
            'personal_stream_reader' => [
                'enabled' => $this->personalStream,
                'cursor_key' => str_repeat('synthetic-rest-cursor-', 2),
            ],
            'accounts' => ['enabled' => false],
            'media' => ['enabled' => true, 'original_directory' => $this->root . '/originals'],
            'erasure' => ['enabled' => false],
            'access' => [
                'roles' => array_combine(
                    $this->rules->keys(),
                    array_map($this->rules->permissions(...), $this->rules->keys()),
                ),
                'default_roles' => $this->rules->defaultRoles(),
            ],
        ]);
        $pair = sodium_crypto_sign_seed_keypair(str_repeat('s', 32));
        $container->extension('calendify_core', [
            'api' => [
                'enabled' => true,
                'security_directory' => $this->root . '/private-security',
                'limiter_key' => str_repeat('synthetic-api-limiter', 3),
                'issuer' => 'https://synthetic.invalid',
                'audience' => 'synthetic-aggregate-http',
                'current_key_id' => 'synthetic',
                'signing_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
                'public_keys' => ['synthetic' => base64_encode(sodium_crypto_sign_publickey($pair))],
            ],
        ]);
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->alias(LoggerInterface::class, 'logger');
        $services->set(AggregateApiActor::class)->autowire()->autoconfigure();
        $services->alias('synthetic.tokens', 'security.token_storage')->public();
        $services->alias('synthetic.api', CalendifyApi::class)->public();
    }
}
