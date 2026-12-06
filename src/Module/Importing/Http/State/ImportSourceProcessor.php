<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\Importing\SourcesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Importing\Http\Resource\ImportSourceInput;
use Calendify\Core\Module\Importing\Http\Resource\ImportSourceResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** @implements ProcessorInterface<mixed,ImportSourceResource> */
final readonly class ImportSourceProcessor implements ProcessorInterface
{
    public function __construct(
        private SourcesInterface $sources,
        private ApiContext $context,
        private UrlGeneratorInterface $urls,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ImportSourceResource {
        if (!$data instanceof ImportSourceInput || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        $source = $this->sources->register(
            $this->context->actor(true),
            Identity::fromString($data->publisher),
            $data->key,
            $data->format,
        );
        $request = $this->context->request();
        $request->attributes->set('_calendify_version', $source->version);
        $request->attributes->set('_calendify_resource', (string) $source->id);
        $request->attributes->set(
            '_calendify_location',
            $this->urls->generate('calendify_import_source', ['id' => (string) $source->id]),
        );

        return new ImportSourceResource((string) $source->id, $source->version);
    }
}
