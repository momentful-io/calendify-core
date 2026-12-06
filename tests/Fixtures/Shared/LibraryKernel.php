<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Host\AuditCorrelationInterface;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\CalendifyCoreBundle;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** Synthetic headless application using the same bundle as production; no UI or HTTP bridge. */
final class LibraryKernel extends Kernel
{
    use MicroKernelTrait;

    /** @param array<string,mixed> $configuration */
    public function __construct(
        private readonly string $root,
        private readonly bool $readers = false,
        private readonly string $databaseUrl = '%env(CALENDIFY_UNREQUESTED_DATABASE)%',
        private readonly array $configuration = [],
        private readonly bool $servingProbe = false,
    ) {
        parent::__construct('library_' . substr(hash('sha256', $root), 0, 12), false);
    }

    public static function serveProbe(): Response
    {
        return new Response('synthetic-core-serving');
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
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
        if ($this->servingProbe) {
            $routes
                ->add('calendify_synthetic_serving', '/synthetic-core-serving')->controller([self::class, 'serveProbe'],
                );
        }
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension(
            'framework',
            ['secret' => 'synthetic-library-kernel', 'test' => true, 'http_method_override' => false],
        );
        $container->extension('calendify_core', array_replace_recursive([
            'database_url' => $this->databaseUrl,
            'accounts' => ['enabled' => false],
            'media' => ['enabled' => false],
            'erasure' => ['enabled' => false],
            'calendar_reader' => ['enabled' => $this->readers, 'cursor_key' => 'synthetic-library-only-cursor-key'],
        ], $this->configuration));
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->alias(LoggerInterface::class, 'logger');
        $services->alias('synthetic.api', CalendifyApi::class)->public();
        $services->alias('synthetic.correlation', AuditCorrelationInterface::class)->public();
        $services->alias('synthetic.roles', 'calendify.core.module.access.configuration.rolerules')->public();
        if ($this->readers) {
            $services->alias('synthetic.catalogue', CatalogueReaderInterface::class)->public();
        }
    }
}
