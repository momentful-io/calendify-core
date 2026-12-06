<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\CalendifyCoreBundle;
use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\SyntheticSocialBrowser;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** Real routing/serialization/Core SQL. Synthetic token storage isolates transport tests from JWT tests. */
final class CapabilityApiKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(
        private readonly string $root,
        private readonly RoleRules $rules,
        private readonly int $totalCap = 1000,
        private readonly bool $personalStream = false,
    ) {
        parent::__construct('test_capability_' . substr(hash('sha256', $root), 0, 12), false);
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

    protected function build(ContainerBuilder $container): void
    {
        // Test-only replacement of external OAuth transport, after the supplied Core composition.
        $container->addCompilerPass(
            new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    foreach (
                        [
                            'calendify.core.social.api_authentication',
                            'calendify.core.social.api_proofs',
                            'calendify.core.social.api_links',
                        ] as $id
                    ) {
                        $container
                            ->getDefinition($id)->setArgument(
                                '$providers',
                                [new Reference(SyntheticSocialBrowser::class)],
                            );
                    }
                }
            },
        );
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
                'session' => ['enabled' => true, 'storage_factory_id' => 'session.storage.factory.mock_file'],
                'csrf_protection' => true,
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
            'accounts' => [
                'enabled' => true,
                'security_directory' => $this->root . '/accounts-security',
                'limiter_key' => str_repeat('synthetic-accounts-key-', 3),
                'dummy_hash' => 'synthetic-unused-hash',
                'registration' => ['enabled' => false],
                'social' => ['enabled' => true, 'providers' => []],
            ],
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
            'exports' => ['enabled' => true],
            'provider_role_requests_enabled' => true,
            'api' => [
                'enabled' => true,
                'human_sessions' => true,
                'security_directory' => $this->root . '/private-security',
                'limiter_key' => str_repeat('synthetic-api-limiter', 3),
                'issuer' => 'https://synthetic.invalid',
                'audience' => 'synthetic-aggregate-http',
                'current_key_id' => 'synthetic',
                'signing_key' => sodium_crypto_sign_secretkey($pair),
                'public_keys' => ['synthetic' => sodium_crypto_sign_publickey($pair)],
            ],
        ]);
        $services = $container->services();
        $services->set(SyntheticSocialBrowser::class)->public();
        $services
            ->set('synthetic.formatter', CalendarFormatter::class)
            ->args(
                [
                    \Symfony\Component\DependencyInjection\Loader\Configurator\inline_service(Closure::class)->factory(
                        [SyntheticCanonicalLinks::class, 'callback'],
                    ),
                ],
            )
            ->tag('calendify.export_formatter');

        $services->set('logger', NullLogger::class);
        $services->alias(LoggerInterface::class, 'logger');
        $services->set(AggregateApiActor::class)->autowire()->autoconfigure();
        $services->alias('synthetic.tokens', 'security.token_storage')->public();
        $services->alias('synthetic.api', CalendifyApi::class)->public();
    }
}
