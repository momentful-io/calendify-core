<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\PersonalUse\Dto\FeedCredentialPage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Module\Personal\Http\State\FeedCredentialsState;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/feed-credentials', name: 'calendify_feed_page', provider: FeedCredentialsState::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'export.feedCredentials.description']],
        openapi: new Operation(
            parameters: [
                new Parameter('after', 'query', schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('locale', 'query', schema: ['type' => 'string', 'default' => 'en', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH]),
                new Parameter('limit', 'query', schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => OccurrenceQuery::MAX_PAGE_SIZE, 'default' => 25]),
            ],
        ),
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class FeedCredentialPageResource
{
    /** @param list<FeedCredentialResource> $items */
    public function __construct(public array $items, public ?string $nextAfter) {}

    public static function from(FeedCredentialPage $page): self
    {
        return new self(
            array_map(FeedCredentialResource::from(...), $page->items),
            null === $page->nextAfter ? null : (string) $page->nextAfter,
        );
    }
}
