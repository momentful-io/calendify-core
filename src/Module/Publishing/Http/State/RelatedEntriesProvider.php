<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\RelatedEntriesResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<RelatedEntriesResource> */
final readonly class RelatedEntriesProvider implements ProviderInterface
{
    public function __construct(private EntryApiInterface $entries, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): RelatedEntriesResource
    {
        $request = $this->context->request();
        $query = $request->query->all();
        if ([] !== array_diff(array_keys($query), ['locale', 'cursor', 'limit', 'incoming'])
            || \count(
                array_filter($query, \is_string(...)),
            ) !== \count($query)
            || (isset($query['limit']) && !preg_match('/\A[1-9][0-9]{0,2}\z/', $query['limit']))
            || !\in_array($query['incoming'] ?? 'false', ['true', 'false', '0', '1'], true)) {
            throw new InvalidInput('request.invalid');
        }
        $request->attributes->set('_calendify_private_read', true);

        return RelatedEntriesResource::from(
            $this->entries->related(
                $this->context->actor(),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                (string) ($uriVariables['relation'] ?? ''),
                \in_array($query['incoming'] ?? 'false', ['true', '1'], true),
                $query['locale'] ?? 'en',
                $query['cursor'] ?? null,
                (int) ($query['limit'] ?? 20),
            ),
        );
    }
}
