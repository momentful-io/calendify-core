<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;

/** Plugin contract describing and validating a publication type; Core owns persistence and authorization. */
interface PublicationTypeProvider
{
    public function describe(): TypeDefinition;

    /** @return iterable<string> Installed local JSON Schema documents, never client documents */
    public function schemas(): iterable;

    /** @return list<Violation> */
    public function validate(PublicationDraft $draft, ValidationContext $context): array;
}
