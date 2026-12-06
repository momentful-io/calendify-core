<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;

/** A person exposed through currently readable entries; no publisher or account metadata. */
final readonly class PersonProfile
{
    /** @param list<PublicationLink> $entries */
    public function __construct(
        public Identity $id,
        public PersonDetails $details,
        public array $entries,
        public ?Identity $nextAfter,
    ) {}
}
