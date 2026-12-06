<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Personal\Http\State\FavoriteSessionsProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/schedules',
        formats: ['json' => ['application/json'], 'xml' => ['application/xml']],
        output: false,
        serialize: false,
        name: 'calendify_favorite_sessions',
        provider: FavoriteSessionsProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['calendar'], 'response' => 'personal_stream_page']],
        openapi: new Operation(
            summary: 'Read the current human account\'s favorite session agenda',
            description: 'Own favorite session occurrences only: exact/whole favorites, current ignores/rights and distinct trusted agenda profile, independent of follows/programme starts. Favorites are always selected before pagination; favorites=0 cannot widen the result. Respect configured content/provider exclusions. Native/API clients use GET publication.context for separately admitted schedule/event links. Current human bearer only; integration credentials have no account-selection capability. Reuses Core personal subscriptions, favorites, ignores, own starts, current rights, deduplication and the configured stream profile. No owner/account selector or editorial calendar header. Selected own run contexts carry only admitted programme titles/start dates/timezones; no unselected or foreign starts. The shared closed calendar query/window/filter grammar and complete temporal evaluation apply. Non-search temporal reads retain current live/strict semantics; nonempty q uses native convenience continuation under either setting, allowing concurrent movement/staleness; collectionWindow=1 requires a collection and is refused. Private/no-store; entity condition headers are unsupported. Incomplete evaluation refuses without partial items. JSON/XML share every field, null and lossless authored string.',
        ),
    ),
], paginationEnabled: false)]
final readonly class FavoriteSessionsResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id) {}
}
