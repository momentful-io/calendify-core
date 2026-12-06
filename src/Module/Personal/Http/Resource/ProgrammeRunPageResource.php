<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRunPage;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/programme-runs',
        name: 'calendify_own_programme_runs',
        provider: ProgrammeRunProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'The current human account\'s active programme starts in UUID order, with continuation. No totals and no other participant\'s starts. Requires a bearer token.',
        ),
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class ProgrammeRunPageResource
{
    /** @param list<ProgrammeRunResource> $items */
    public function __construct(public array $items, public ?string $nextAfter) {}

    public static function from(ProgrammeRunPage $page): self
    {
        return new self(
            array_map(ProgrammeRunResource::from(...), $page->items),
            null === $page->nextAfter ? null : (string) $page->nextAfter,
        );
    }
}
