<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\DeletionApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\DeletionResultResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationDeletionInput;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use LogicException;

/** Bodyless single-target conditions and explicit multi-root aggregate revisions.
 * @implements ProcessorInterface<mixed,DeletionResultResource|null>
 * Bodyless deletion translates current HTTP conditions and typed deletion acknowledgements.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PublicationDeletionProcessor implements ProcessorInterface
{
    public function __construct(
        private DeletionApiInterface $deletions,
        private ApiContext $context,
        private CalendifyApi $api,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ?DeletionResultResource {
        $request = $this->context->request();
        if ($operation instanceof Delete) {
            if ('' !== $request->getContent() || [] !== $request->query->all()
                || $request->headers->has(
                    'If-None-Match',
                )) {
                throw new InvalidInput('request.invalid');
            }
            $resource = match ($operation->getClass()) {
                EntryResource::class => $this->api->entries,
                CollectionResource::class => $this->api->collections,
                default => throw new LogicException('api.invalid_authored_resource'),
            };
            $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
            $version = EntityTags::expectedVersion($request->headers->get('If-Match'), 'publication', $id);
            $resource->deleteOne($this->context->actor(true), $id, $version);

            return null;
        }
        if (!$data instanceof PublicationDeletionInput || [] !== $request->query->all()
            || $request->headers->has('If-Match')
            || $request->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }
        $result = $this->deletions->deleteMany($this->context->actor(true), $data->versions());

        return new DeletionResultResource($result->deleted);
    }
}
