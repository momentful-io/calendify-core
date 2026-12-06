<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Publication\PublishingState;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Extension\Contract\Type\PublicationTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use JsonException;
use SensitiveParameter;

/** Creation input for one authored definition; it is neither a SQL row nor an authority grant.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PublicationDraft
{
    public const string SLUG_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,159}\z/';

    /** The value of a `Visibility` case. */
    public string $visibility;

    /** The value of a `PublishingState` case. */
    public string $state;

    public function __construct(
        public Identity $publisher,
        public string $type,
        public string $locale,
        public string $title,
        public string $slug,
        #[SensitiveParameter] public string $payload,
        Visibility|string $visibility = Visibility::Private,
        PublishingState|string $state = PublishingState::Draft,
        public FixedTimeDefinition|RelativeTimeDefinition|ContextTimeInput|null $time = null,
        public ?string $summary = null,
        public ?string $body = null,
        public ?ContentDetails $details = null,
        public ?string $website = null,
        public ?LocationDetails $location = null,
        public ?Identity $locationId = null,
        public ?PeopleSelection $people = null,
        public ?CategorySelection $categories = null,
        public ?Identity $context = null,
        public ?string $contextVersion = null,
        public ?string $contextTimezone = null,
    ) {
        $this->visibility = self::choice($visibility);
        $this->state = self::choice($state);
        $this->validateContextTimezone();
        new PublicationText($locale, $title, $summary, $body);
        if ((null === $context) !== (null === $contextVersion)) {
            throw new InvalidInput('publication.invalid_context');
        }
        if (null !== $location && null !== $locationId) {
            throw new InvalidInput('location.ambiguous_input');
        }
        if (null !== $website) {
            new PublicationWebsite($website);
        }
        if (!preg_match(self::SLUG_PATTERN, $slug)) {
            throw new InvalidInput('publication.invalid_text');
        }
        if (null === Visibility::tryFrom($this->visibility) || null === PublishingState::tryFrom($this->state)) {
            throw new InvalidInput('publication.invalid_state');
        }
    }

    private static function choice(Visibility|PublishingState|string $choice): string
    {
        return \is_string($choice) ? $choice : $choice->value;
    }

    private function validateContextTimezone(): void
    {
        if (null === $this->contextTimezone) {
            return;
        }
        if (!$this->time instanceof RelativeTimeDefinition) {
            throw new InvalidInput('time.context_relative_required');
        }
        (new LocalTimeResolver())->timezone($this->contextTimezone);
    }

    /** Construct a payload from its owning type (provider or descriptor); validation and authorization still run at create.
     * @param array<string,mixed> $data type-specific fields, encoded as an object even when empty
     */
    public static function forType(
        TypeDefinition|PublicationTypeProvider $type,
        Identity $publisher,
        string $locale,
        string $title,
        string $slug,
        #[SensitiveParameter] array $data = [],
        Visibility|string $visibility = Visibility::Private,
        PublishingState|string $state = PublishingState::Draft,
        FixedTimeDefinition|RelativeTimeDefinition|ContextTimeInput|null $time = null,
        ?string $summary = null,
        ?string $body = null,
        ?ContentDetails $details = null,
        ?string $website = null,
        ?LocationDetails $location = null,
        ?Identity $locationId = null,
        ?PeopleSelection $people = null,
        ?CategorySelection $categories = null,
        ?Identity $context = null,
        ?string $contextVersion = null,
        ?string $contextTimezone = null,
    ): self {
        $type = $type instanceof PublicationTypeProvider ? $type->describe() : $type;
        try {
            $payload = json_encode(['schema' => $type->payloadSchema, 'data' => (object) $data], \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidInput('json.invalid');
        }

        return new self(
            publisher: $publisher,
            type: $type->key,
            locale: $locale,
            title: $title,
            slug: $slug,
            payload: $payload,
            visibility: $visibility,
            state: $state,
            time: $time,
            summary: $summary,
            body: $body,
            details: $details,
            website: $website,
            location: $location,
            locationId: $locationId,
            people: $people,
            categories: $categories,
            context: $context,
            contextVersion: $contextVersion,
            contextTimezone: $contextTimezone,
        );
    }

    /** Bind a source-resolved canonical parent without changing authored fields. */
    public function withContext(Identity $context, string $version): self
    {
        return new self(
            publisher: $this->publisher,
            type: $this->type,
            locale: $this->locale,
            title: $this->title,
            slug: $this->slug,
            payload: $this->payload,
            visibility: $this->visibility,
            state: $this->state,
            time: $this->time,
            summary: $this->summary,
            body: $this->body,
            details: $this->details,
            website: $this->website,
            location: $this->location,
            locationId: $this->locationId,
            people: $this->people,
            categories: $this->categories,
            context: $context,
            contextVersion: $version,
            contextTimezone: $this->contextTimezone,
        );
    }

    /** Preserve the complete editorial request while replacing a once-resolved time input. */
    public function resolvedTime(FixedTimeDefinition $time): self
    {
        return new self(
            $this->publisher, $this->type, $this->locale, $this->title, $this->slug, $this->payload,
            $this->visibility, $this->state, $time, $this->summary, $this->body, $this->details, $this->website,
            $this->location, $this->locationId, $this->people, $this->categories, $this->context, $this->contextVersion,
        );
    }
}
