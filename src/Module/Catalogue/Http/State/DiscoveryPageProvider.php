<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Publishing\DiscoveryReaderInterface;
use Calendify\Core\Integration\Http\DiscoveryQueryInput;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Module\Catalogue\Http\Resource\DiscoveryPageResource;
use Calendify\Core\Module\Catalogue\Http\Resource\DiscoverySectionsResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProviderInterface<DiscoverySectionsResource|DiscoveryPageResource> */
final readonly class DiscoveryPageProvider implements ProviderInterface
{
    public function __construct(private ApiContext $context, private ?DiscoveryReaderInterface $reader = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): DiscoverySectionsResource|DiscoveryPageResource {
        $this->context->unconditional();
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        $reader = $this->reader ?? throw new HttpException(503, 'capability.unavailable');
        $listing = !isset($uriVariables['section']);
        $query = DiscoveryQueryInput::from($request, listing: $listing);
        if ($listing) {
            $sections = array_map(static fn($section): array => [
                'key' => $section->key,
                'title' => $section->label($query['locale']),
                'pageSize' => $section->pageSize,
                'requiresSeed' => $reader->requiresSeed($section->key),
                'requiresAccount' => $reader->requiresAccount($section->key),
            ], $reader->sections());

            return new DiscoverySectionsResource($sections, $query['locale']);
        }
        $section = (string) $uriVariables['section'];
        $page = $reader->read($this->context->actor(), $section, ...$query);

        return DiscoveryPageResource::from($section, CataloguePageResource::from($page));
    }
}
