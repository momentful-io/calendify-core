<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationEditingResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** The Library operation independently admits preview fields; manage authority alone cannot reveal them.
 * @implements ProviderInterface<PublicationEditingResource>
 */
final readonly class PublicationEditingProvider implements ProviderInterface
{
    public function __construct(private EditorialWorkspaceInterface $editorial, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): PublicationEditingResource {
        $this->context->unconditional();
        $query = CatalogueQueryInput::query($this->context->request(), ['locale', 'field']);
        $actor = $this->context->actor(true);
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $view = match ($query['field'] ?? 'publication') {
            'publication' => $this->editorial->item($actor, $id, $query['locale'] ?? 'en'),
            'categories' => $this->editorial->categoryItem($actor, $id, $query['locale'] ?? 'en'),
            default => throw new InvalidInput('request.invalid'),
        };
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        $request->attributes->set(
            '_calendify_write_etag',
            EntityTags::aggregateTag('publication', $id, $view->version),
        );

        return PublicationEditingResource::from($view);
    }
}
