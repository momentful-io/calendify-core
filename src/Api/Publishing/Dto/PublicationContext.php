<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\IdentityAccess\Dto\Publisher;
use Calendify\Core\Api\Value\Identity;

/** Current canonical context, independently readable main collection and associated collections. */
final readonly class PublicationContext
{
    /** @param list<PublicationLink> $parents Nearest first, at most the existing two canonical/context steps
     * @param list<PublicationLink> $collections Associated collections of the root and admitted contexts
     */
    public function __construct(
        public Identity $id,
        public ?Publisher $publisher,
        public array $parents,
        public array $collections,
        public ?Identity $nextAfter,
        public string $locale,
        public bool $publiclyReadable = false,
        public ?string $contextTimezone = null,
        public ?PublicationLink $mainCollection = null,
    ) {}
}
