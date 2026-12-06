<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\MembershipPageResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use LogicException;

/** @implements ProviderInterface<MembershipPageResource> */
final readonly class MembershipPageProvider implements ProviderInterface
{
    public function __construct(private CollectionApiInterface $collections, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MembershipPageResource
    {
        $query = $this->context->request()->query->all();
        if ([] !== array_diff(array_keys($query), ['locale', 'after', 'limit'])
            || \count(
                array_filter($query, \is_string(...)),
            ) !== \count($query)
            || (isset($query['limit']) && !preg_match('/\A[1-9][0-9]{0,2}\z/', $query['limit']))) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->request()->attributes->set('_calendify_private_read', true);

        $public = 'calendify_collection_entries' === $operation->getName();
        $actor = $this->context->actor(!$public);
        $collection = Identity::fromString((string) ($uriVariables['collection'] ?? ''));
        $after = isset($query['after']) ? Identity::fromString($query['after']) : null;
        $page = $public
            ? $this->collections->entries(
                $actor,
                $collection,
                $query['locale'] ?? 'en',
                $after,
                (int) ($query['limit'] ?? 30),
            )
            : $this->collections->members(
                $actor ?? throw new LogicException('api.missing_actor'),
                $collection,
                $query['locale'] ?? 'en',
                $after,
                (int) ($query['limit'] ?? 30),
            );

        $this->context->request()->attributes->set(
            '_calendify_write_etag',
            EntityTags::aggregateTag('publication', $collection, $page->version),
        );

        return MembershipPageResource::from($page);
    }
}
