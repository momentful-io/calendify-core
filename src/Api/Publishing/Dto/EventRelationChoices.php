<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Management-only completeness; unreadable current targets never become an empty replacement. */
final readonly class EventRelationChoices
{
    /** @param array<string,list<PublicationLink>> $current Independently readable links only. */
    public function __construct(
        public Identity $id,
        public string $version,
        public bool $previewAvailable,
        public array $current,
        public CataloguePage $choices,
    ) {}
}
