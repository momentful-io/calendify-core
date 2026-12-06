<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\Importing\SourcesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Importing\Http\Resource\ImportSourceResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<ImportSourceResource> */
final readonly class ImportSourceProvider implements ProviderInterface
{
    public function __construct(private SourcesInterface $sources, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ImportSourceResource
    {
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $source = $this->sources->current(
            $this->context->actor(true),
            Identity::fromString((string) ($uriVariables['id'] ?? '')),
        );
        $this->context->request()->attributes->set('_calendify_version', $source->version);
        $this->context->request()->attributes->set('_calendify_resource', (string) $source->id);

        return new ImportSourceResource((string) $source->id, $source->version);
    }
}
