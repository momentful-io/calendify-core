<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Personal;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\PersonalUse\PersonalStreamReaderInterface;
use Calendify\Core\CalendifyCoreBundle;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/** No SQL/data dependency: the fixed unreachable DSN must remain unopened. */
final class PersonalStreamKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(
        private readonly string $root,
        private readonly bool $enabled,
        private readonly string $key,
    ) {
        parent::__construct('test_personal_' . substr(hash('sha256', $root), 0, 12), false);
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

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'synthetic-personal-composition', 'test' => true]);
        $container->extension('calendify_core', [
            'database_url' => 'mysql://root@127.0.0.1:1/calendify_synthetic_unopened',
            'personal_stream_reader' => ['enabled' => $this->enabled, 'cursor_key' => $this->key],
        ]);
        $container->services()->set(LoggerInterface::class, NullLogger::class);
        $container->services()->alias('synthetic.api', CalendifyApi::class)->public();
        $container->services()->alias('synthetic.connection', 'calendify.core.connection')->public();
        if ($this->enabled) {
            $container->services()->alias('synthetic.personal', PersonalStreamReaderInterface::class)->public();
        }
    }
}
