<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProviderInterface<CataloguePageResource> */
final readonly class CataloguePageProvider implements ProviderInterface
{
    public function __construct(private ApiContext $context, private ?CatalogueReaderInterface $reader = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CataloguePageResource
    {
        $this->context->unconditional();
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        $page = ($this->reader ?? throw new HttpException(503, 'capability.unavailable'))->read(
            $this->context->actor(),
            CatalogueQueryInput::from($request),
        );

        return CataloguePageResource::from($page);
    }
}
