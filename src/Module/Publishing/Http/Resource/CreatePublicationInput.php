<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

final readonly class CreatePublicationInput
{
    public function __construct(
        public string $publisher,
        public string $type,
        public string $locale,
        public string $title,
        public string $slug,
        #[ApiProperty(openapiContext: [
            'oneOf' => [['type' => 'object'], ['type' => 'string']],
            'description' => 'JSON requests contain the installed type payload object; XML contains its escaped JSON object text.',
        ])]
        #[SensitiveParameter] public mixed $payload,
        public string $visibility = 'private',
        public string $state = 'draft',
        public ?TimeInput $time = null,
        public ?string $summary = null,
        public ?string $body = null,
        public ?string $eventStatus = null,
        public ?string $spokenLocale = null,
        public ?string $website = null,
        public ?LocationDetailsInput $location = null,
        public ?string $locationId = null,
        public ?PeopleInput $people = null,
        public ?CategoriesInput $categories = null,
        public ?string $context = null,
        public ?string $contextVersion = null,
        public ?string $creationId = null,
    ) {}

    /** Shared transport conversion for ordinary creation and source-owned bulk definitions. */
    public function draft(string $payload): PublicationDraft
    {
        $details = null === $this->eventStatus && null === $this->spokenLocale
            ? null
            : new ContentDetails(
                $this->eventStatus ?? 'scheduled', $this->spokenLocale,
            );

        return new PublicationDraft(
            Identity::fromString($this->publisher),
            $this->type,
            $this->locale,
            $this->title,
            $this->slug,
            $payload,
            $this->visibility,
            $this->state,
            $this->time?->definition(),
            $this->summary,
            $this->body,
            $details,
            $this->website,
            $this->location?->definition(),
            null === $this->locationId ? null : Identity::fromString($this->locationId),
            $this->people?->selection(),
            $this->categories?->selection(),
            null === $this->context ? null : Identity::fromString($this->context),
            $this->contextVersion,
            'relative' === $this->time?->shape ? $this->time->timezone : null,
        );
    }
}
