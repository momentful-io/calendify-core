<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Publishing\Http\Resource\AuthoredResource;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use LogicException;

/** @implements ProviderInterface<AuthoredResource> */
final readonly class PublicationProvider implements ProviderInterface
{
    public function __construct(private CalendifyApi $api, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AuthoredResource
    {
        QuerySyntax::validate($this->context->request(), ['locale']);
        $locale = $this->context->request()->query->get('locale', 'en');
        if (\strlen($locale) > 35 || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)) {
            throw new InvalidInput('publication.invalid_locale');
        }
        $actor = $this->context->actor();
        [$resource, $representation] = match ($operation->getClass()) {
            EntryResource::class => [$this->api->entries, EntryResource::class],
            CollectionResource::class => [$this->api->collections, CollectionResource::class],
            default => throw new LogicException('api.invalid_authored_resource'),
        };
        $id = \in_array($operation->getName(), ['calendify_entry_resolve', 'calendify_collection_resolve'], true)
            ? $resource->resolve(
                $actor,
                Identity::fromString((string) ($uriVariables['publisher'] ?? '')),
                (string) ($uriVariables['slug'] ?? ''),
            )?->id
            : Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $view = null === $id ? null : $resource->get($actor, $id, $locale);
        if (null === $view) {
            return null;
        }
        $this->context->request()->attributes->set('_calendify_version', $view->version);
        $this->context->request()->attributes->set(
            '_calendify_write_etag',
            EntityTags::aggregateTag('publication', $view->id, $view->version),
        );

        return $representation::from($view);
    }
}
