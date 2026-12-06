<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\PersonPage;
use Calendify\Core\Module\Publishing\Http\State\PersonProcessor;
use Calendify\Core\Module\Publishing\Http\State\PersonProvider;

#[ApiResource(operations: [
    new Get(uriTemplate: '/publishers/{publisher}/people', uriVariables: [
        'publisher' => new Link(
            parameterName: 'publisher', fromClass: self::class, identifiers: ['publisher'],
        ),
    ], name: 'calendify_person_catalogue', provider: PersonProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'People of one publisher\'s catalogue. Requires a bearer token; the list grants no publication or private-account access.',
        )),
    new Post(
        uriTemplate: '/publishers/{publisher}/people',
        input: PersonInput::class,
        output: PersonResource::class,
        read: false,
        processor: PersonProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Post(
        uriTemplate: '/publishers/{publisher}/people/bulk',
        description: 'Create1..500 entries with required creation UUIDs. Requires current person.manage; existing identities conflict and never update. The whole request commits or rolls back together. Recover uncertain outcomes with currently authorized reads. No query or entity precondition headers. Private/no-store.',
        validationContext: ['groups' => ['catalogue.bulk']],
        input: PersonBulkInput::class,
        output: PersonPageResource::class,
        read: false,
        processor: PersonProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class PersonPageResource
{
    /** @param list<PersonResource> $items
     * @param list<string> $roles
     */
    public function __construct(
        public string $publisher,
        public array $items,
        public ?string $nextAfter,
        public bool $canManage,
        public array $roles = [],
    ) {}

    public static function from(PersonPage $page): self
    {
        return new self(
            (string) $page->publisher,
            array_map(PersonResource::from(...), $page->items),
            null === $page->nextAfter ? null : (string) $page->nextAfter,
            $page->canManage,
            $page->roles,
        );
    }
}
