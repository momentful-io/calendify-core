<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared\HostApi;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;

/**
 * @implements ProviderInterface<HostItem>
 * @implements ProcessorInterface<HostItem,HostItem>
 */
final class HostProvider implements ProviderInterface, ProcessorInterface
{
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): HostItem
    {
        return new HostItem();
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): HostItem
    {
        return new HostItem();
    }
}
