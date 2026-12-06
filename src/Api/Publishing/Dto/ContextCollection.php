<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

/** Independently readable collection and its admitted content context; period is existing metadata. */
final readonly class ContextCollection
{
    public function __construct(
        public PublicationLink $collection,
        public PublicationLink $context,
        public ?CollectionPeriod $period,
    ) {}
}
