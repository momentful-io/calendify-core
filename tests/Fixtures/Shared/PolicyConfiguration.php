<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\CalendifyCoreBundle;
use LogicException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

/** Actual Core bundle normalization over invented settings, no kernel/SQL/private storage. */
final class PolicyConfiguration
{
    /** @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    public static function core(array $changes = []): array
    {
        $extension = (new CalendifyCoreBundle())->getContainerExtension();
        if (!$extension instanceof Extension) {
            throw new LogicException('synthetic.missing_extension');
        }
        $configuration = $extension->getConfiguration([], new ContainerBuilder()) ?? throw new LogicException(
            'synthetic.missing_configuration',
        );

        return (new Processor())->processConfiguration(
            $configuration,
            [['database_url' => 'mysql://invented:private-database@127.0.0.1:1/never_connect'], $changes],
        );
    }
}
