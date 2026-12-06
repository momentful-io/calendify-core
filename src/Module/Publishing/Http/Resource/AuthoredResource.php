<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as Publication;
use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Dto\ScheduleRoom;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Shared\Json\StrictJson;

/** Shared representation fields; entries and collections are the authored resources. */
readonly class AuthoredResource
{
    /** @param list<array<string, string|null>> $rules
     * @param list<ParticipantResource> $people
     * @param list<string> $warnings
     * @param list<CategoryResource> $categories
     * @param list<array{location:LocationResource,liveStreamUrl:?string}>                                        $rooms
     * @param array<string,list<array{id:string,kind:string,type:string,title:?string,titleLocale:?string}>>|null $relations
     */
    final public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public string $kind,
        public string $type,
        public string $version,
        public string $title,
        public ?string $summary,
        public ?string $body,
        public mixed $payload,
        public bool $typeAvailable,
        public array $rules,
        public ?string $eventStatus,
        public ?string $spokenLocale,
        public ?string $website = null,
        public ?LocationResource $location = null,
        public array $people = [],
        public array $categories = [],
        public array $rooms = [],
        public bool $personallyStartable = false,
        public ?CollectionPeriod $period = null,
        public ?string $liveStreamUrl = null,
        public ?array $relations = null,
        public ?string $slug = null,
        public array $warnings = [],
    ) {}

    /** @param list<string> $warnings Safe codes from the completed write; ordinary reads have none. */
    public static function from(Publication $view, array $warnings = []): static
    {
        return new static(
            (string) $view->id,
            $view->kind->value,
            $view->type,
            $view->version,
            $view->title,
            $view->summary,
            $view->body,
            (new StrictJson())->decode($view->payload),
            $view->typeAvailable,
            $view->rules,
            $view->details?->eventStatus,
            $view->details?->spokenLocale,
            $view->website,
            null === $view->location ? null : LocationResource::from($view->location),
            array_map(ParticipantResource::from(...), $view->people),
            array_map(CategoryResource::from(...), $view->categories),
            array_map(
                static fn(ScheduleRoom $room): array => [
                    'location' => LocationResource::from($room->location),
                    'liveStreamUrl' => $room->liveStreamUrl,
                ],
                $view->rooms,
            ),
            $view->personallyStartable,
            $view->period,
            $view->liveStreamUrl,
            EventType::KEY === $view->type ? array_map(
                static fn(array $targets): array => array_map(static fn(PublicationLink $link): array
                    => [
                        'id' => (string) $link->id,
                        'kind' => $link->kind->value,
                        'type' => $link->type,
                        'title' => $link->title,
                        'titleLocale' => $link->titleLocale,
                    ], $targets),
                $view->relations + ['follow-up' => [], 'substitute' => []],
            ) : null,
            $view->slug,
            $warnings,
        );
    }
}
