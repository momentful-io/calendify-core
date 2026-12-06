<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\Importing\RunsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Importing\Http\Resource\ImportRunResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<ImportRunResource> */
final readonly class ImportRunProvider implements ProviderInterface
{
    public function __construct(private RunsInterface $runs, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ImportRunResource
    {
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $source = Identity::fromString((string) ($uriVariables['source'] ?? ''));
        $run = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $result = $this->runs->current($this->context->actor(true), $source, $run);
        $this->context->request()->attributes->set('_calendify_resource', (string) $run);

        return ImportRunResource::from($result, (string) $source);
    }
}
