<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\PersonProfile;
use Calendify\Core\Module\Publishing\Http\State\PersonProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/people/{id}/profile',
        description: 'Name, biography and paginated entry links, available only through a current readable use. Optional after (entry UUID), limit (1..100, default 25) and locale. Missing, unused and private-only persons return the same 404. No publisher/account metadata or management authority. Private/no-store.',
        name: 'calendify_person_profile',
        provider: PersonProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
        openapi: new Operation(
            description: 'Profile of a person: name, biography and the related entries that the viewer may currently read. Anonymous access is allowed.',
        ),
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class PersonProfileResource
{
    /** @param list<array{id:string,kind:string,type:string,title:?string,titleLocale:?string}> $entries */
    public function __construct(
        public string $id,
        public PersonDetailsInput $details,
        public array $entries,
        public ?string $nextAfter,
    ) {}

    public static function from(PersonProfile $profile): self
    {
        return new self(
            (string) $profile->id,
            new PersonDetailsInput(
                $profile->details->displayName,
                $profile->details->biography,
                $profile->details->website,
                $profile->details->labels,
            ),
            array_map(PublicationContextResource::link(...), $profile->entries), $profile->nextAfter?->__toString(),
        );
    }
}
