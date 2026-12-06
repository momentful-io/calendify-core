<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\Importing\CompletionsInterface;
use Calendify\Core\Api\Operations\Importing\RunsInterface;
use Calendify\Core\Api\Operations\Importing\SourcesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Importing\Http\ImportDocumentDecoder;
use Calendify\Core\Module\Importing\Http\Resource\ImportRunInput;
use Calendify\Core\Module\Importing\Http\Resource\ImportRunResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed,ImportRunResource> */
final readonly class ImportRunProcessor implements ProcessorInterface
{
    public function __construct(
        private SourcesInterface $sources,
        private RunsInterface $runs,
        private CompletionsInterface $completions,
        private ImportDocumentDecoder $decoder,
        private ApiContext $context,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ImportRunResource {
        if (!$data instanceof ImportRunInput || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        $actor = $this->context->actor(true);
        $source = Identity::fromString((string) ($uriVariables['source'] ?? ''));
        $this->sources->current($actor, $source);
        $document = $this->decoder->decode($data->document);
        $begin = 'calendify_import_run_begin' === $operation->getName();
        $run = Identity::fromString($begin ? ($data->request ?? '') : (string) ($uriVariables['id'] ?? ''));
        $this->context->request()->attributes->set('_calendify_resource', (string) $run);
        if ($begin) {
            return ImportRunResource::from(
                $this->runs->begin($actor, $source, $run, $data->sourceVersion ?? '', $document),
                (string) $source,
            );
        }
        if ('calendify_import_run_advance' === $operation->getName()) {
            return ImportRunResource::from(
                $this->runs->advance(
                    $actor,
                    $source,
                    $run,
                    $data->nextGraph ?? -1,
                    $document,
                    $data->maxGraphs,
                    $data->atomic,
                ),
                (string) $source,
            );
        }
        if ('calendify_import_run_preview' === $operation->getName()) {
            $plan = $this->completions->preview($actor, $source, $run, $document);

            return ImportRunResource::from($this->runs->current($actor, $source, $run), (string) $source, $plan);
        }

        return ImportRunResource::from(
            $this->completions->complete($actor, $source, $run, $document, $data->acceptedPlan((string) $run)),
            (string) $source,
        );
    }
}
