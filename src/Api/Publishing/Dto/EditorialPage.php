<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\IdentityAccess\Dto\PublisherEditingContext;

/**
 * Bounded authoring metadata; never an occurrence/calendar or personal-stream page.
 *
 * @template T of PublisherEditingContext|PublicationEditingContext
 */
final readonly class EditorialPage
{
    /** @param list<T> $items */
    public function __construct(
        public array $items,
        public ?string $nextAfter,
        public bool $canCreatePublisher = false,
    ) {}
}
