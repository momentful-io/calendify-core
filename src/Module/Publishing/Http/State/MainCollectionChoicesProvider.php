<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\Resource\MainCollectionChoicesResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<MainCollectionChoicesResource> */
final readonly class MainCollectionChoicesProvider implements ProviderInterface
{
    public function __construct(private EditorialWorkspaceInterface $editorial, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): MainCollectionChoicesResource {
        $request = $this->context->request();
        $query = $request->query->all();
        if ([] !== array_diff(array_keys($query), ['locale', 'after', 'limit'])
            || \count(
                array_filter($query, \is_string(...)),
            ) !== \count($query)
            || (isset($query['limit']) && !preg_match('/\A[1-9][0-9]{0,2}\z/', $query['limit']))) {
            throw new InvalidInput('request.invalid');
        }
        $request->attributes->set('_calendify_private_read', true);
        $page = $this->editorial->mainCollectionChoices(
            $this->context->actor(true),
            Identity::fromString((string) ($uriVariables['id'] ?? '')),
            $query['locale'] ?? 'en',
            isset($query['after']) ? Identity::fromString($query['after']) : null,
            (int) ($query['limit'] ?? 30),
        );

        return MainCollectionChoicesResource::from($page);
    }
}
