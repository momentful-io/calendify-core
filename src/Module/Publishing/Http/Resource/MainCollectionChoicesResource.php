<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Publishing\Dto\MainCollectionChoices;
use Calendify\Core\Api\Publishing\Dto\MainCollectionOption;
use Calendify\Core\Module\Publishing\Http\State\MainCollectionChoicesProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/publications/{id}/main-collection/choices',
        openapi: new Operation(
            summary: 'Choose a main collection from existing memberships',
            description: 'Requires current type-management authority. Current selection and membership choices require independent read permissions. An unavailable preview does not imply an empty current selection. Only readable parent identities/titles enter the page or continuation. No ownership, attachment or canonical-session context is inferred. Private/no-store.',
            parameters: [
                new Parameter('locale', 'query', 'Requested title language.', false, schema: [
                    'type' => 'string',
                    'maxLength' => 35,
                ]),
                new Parameter(
                    'after',
                    'query',
                    'Last readable choice UUID from the preceding page.',
                    false,
                    schema: ['type' => 'string', 'format' => 'uuid'],
                ),
                new Parameter('limit', 'query', 'Page size, default 30.', false, schema: [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                ]),
            ],
        ),
        name: 'calendify_main_collection_choices',
        provider: MainCollectionChoicesProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class MainCollectionChoicesResource
{
    /** @param array{id:string,title:?string,titleLocale:?string}|null $current
     * @param list<array{id:string,title:?string,titleLocale:?string}> $choices
     */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $version,
        public bool $previewAvailable,
        public ?array $current,
        public array $choices,
        public ?string $next,
        public string $kind,
    ) {}

    public static function from(MainCollectionChoices $page): self
    {
        return new self(
            (string) $page->id,
            $page->version,
            $page->previewAvailable,
            null === $page->current ? null : self::option($page->current),
            array_map(self::option(...), $page->choices),
            $page->next,
            $page->kind->value,
        );
    }

    /** @return array{id:string,title:?string,titleLocale:?string} */
    private static function option(MainCollectionOption $option): array
    {
        return ['id' => (string) $option->id, 'title' => $option->title, 'titleLocale' => $option->titleLocale];
    }
}
