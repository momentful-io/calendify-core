<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\AuthoredResource;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\CreatePublicationInput;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;
use LogicException;

/** @implements ProcessorInterface<mixed, AuthoredResource|WriteAcknowledgement> * Creation translation touches the required typed draft, identity and acknowledgement contracts.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class CreatePublicationProcessor implements ProcessorInterface
{
    public function __construct(private CalendifyApi $api, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): AuthoredResource|WriteAcknowledgement {
        if (!$data instanceof CreatePublicationInput) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        $resource = match ($operation->getClass()) {
            EntryResource::class => $this->api->entries,
            CollectionResource::class => $this->api->collections,
            default => throw new LogicException('api.invalid_authored_resource'),
        };
        $actor = $this->context->actor(true);
        $result = $resource->create(
            $actor,
            $data->draft($this->context->payload($data->payload)),
            null === $data->creationId ? null : Identity::fromString($data->creationId),
        );
        $this->context->request()->attributes->set('_calendify_version', $result->version);
        $this->context->request()->attributes->set('_calendify_write_etag', EntityTags::tag($result));
        $this->context->request()->attributes->set(
            '_calendify_content_location',
            $this->context->authoredLocation((string) $result->id, $operation->getClass()),
        );
        $this->context->request()->attributes->set(
            '_calendify_location',
            $this->context->authoredLocation((string) $result->id, $operation->getClass()),
        );
        $this->context->request()->attributes->set('_calendify_resource', (string) $result->id);

        $view = $resource->get($actor, $result->id, $data->locale);
        if (null !== $view) {
            $representation = $operation->getClass();
            $this->context->request()->attributes->set(
                '_calendify_write_etag',
                EntityTags::aggregateTag('publication', $view->id, $view->version),
            );

            return $representation::from($view, $result->warnings);
        }

        return new WriteAcknowledgement((string) $result->id, $result->version);
    }
}
