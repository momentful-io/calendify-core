<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\AuthoredPublicationsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\ContextCollectionsResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationContextResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<PublicationContextResource|ContextCollectionsResource> */
final readonly class PublicationContextProvider implements ProviderInterface
{
    public function __construct(private AuthoredPublicationsInterface $publications, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): PublicationContextResource|ContextCollectionsResource {
        $this->context->unconditional();
        $this->rawQuery();
        $query = $this->context->request()->query->all();
        if ([] !== array_diff(array_keys($query), ['locale', 'after', 'limit'])
            || !array_all(
                $query,
                static fn(mixed $value): bool => \is_string($value),
            )
            || !preg_match('/\A(?:[1-9][0-9]?|100)\z/', $query['limit'] ?? '20')) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->request()->attributes->set('_calendify_private_read', true);
        if (\in_array(
            $operation->getName(),
            ['calendify_entry_context_collections', 'calendify_collection_context_collections'],
            true,
        )) {
            return ContextCollectionsResource::from(
                $this->publications->contextCollections(
                    $this->context->actor(),
                    Identity::fromString((string) ($uriVariables['id'] ?? '')),
                    $query['locale'] ?? 'en',
                    isset($query['after']) ? Identity::fromString($query['after']) : null,
                    (int) ($query['limit'] ?? 20),
                ),
            );
        }

        return PublicationContextResource::from(
            $this->publications->context(
                $this->context->actor(),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                $query['locale'] ?? 'en',
                isset($query['after']) ? Identity::fromString($query['after']) : null,
                (int) ($query['limit'] ?? 20),
            ),
        );
    }

    private function rawQuery(): void
    {
        $request = $this->context->request();
        $raw = $request->server->get('QUERY_STRING', '');
        if (!\is_string($raw) || \strlen($raw) > 4096 || '' !== $request->getContent()) {
            throw new InvalidInput('request.invalid');
        }
        $seen = [];
        foreach ('' === $raw ? [] : explode('&', $raw) as $part) {
            $key = urldecode(explode('=', $part, 2)[0]);
            if (!\in_array($key, ['locale', 'after', 'limit'], true) || isset($seen[$key])) {
                throw new InvalidInput('request.invalid');
            }
            $seen[$key] = true;
        }
    }
}
