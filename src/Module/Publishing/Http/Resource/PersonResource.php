<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\Person;
use Calendify\Core\Module\Publishing\Http\State\PersonProcessor;
use Calendify\Core\Module\Publishing\Http\State\PersonProvider;

#[ApiResource(operations: [
    new Get(uriTemplate: '/people/{id}/editing', name: 'calendify_person_editing', provider: PersonProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'publishing.editorial.vocabulary', 'append' => 'publishing.editorial.privateRead']]),
    new Get(uriTemplate: '/people/{id}', name: 'calendify_person', provider: PersonProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'One person of a publisher catalogue, subject to current authority. Requires a bearer token.',
        )),
    new Patch(uriTemplate: '/people/{id}', input: PersonInput::class, read: false, processor: PersonProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'person']]),
    new Delete(uriTemplate: '/people/{id}', input: false, read: false, processor: PersonProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'precondition' => 'person', 'description' => 'publishing.catalogue.delete.description']]),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class PersonResource
{
    public function __construct(
        public string $id,
        public string $publisher,
        public string $version,
        public PersonDetailsInput $details,
    ) {}

    public static function from(Person $person): self
    {
        return new self(
            (string) $person->id, (string) $person->publisher, $person->version,
            new PersonDetailsInput(
                $person->details->displayName,
                $person->details->biography,
                $person->details->website,
                $person->details->labels,
            ),
        );
    }
}
