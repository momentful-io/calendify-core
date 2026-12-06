<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use Calendify\Core\Api\Value\Identity;

/** Authorized single authored entry/collection snapshot; not an occurrence/calendar page. */
readonly class AuthoredItem
{
    public ?ContentDetails $details;
    public Identity $id;
    public PublicationKind $kind;
    public string $type;
    public string $version;
    public string $title;
    public ?string $slug;
    public ?string $summary;
    public ?string $body;
    public string $payload;
    public bool $typeAvailable;
    public bool $personallyStartable;
    public ?CollectionPeriod $period;
    public ?string $liveStreamUrl;
    /** @var list<array<string, string|null>> */
    public array $rules;
    /** @var array<string, string> */
    public array $textLocales;
    public ?string $website;
    public ?Location $location;
    /** @var list<Participant> */
    public array $people;
    /** @var list<Category> */
    public array $categories;
    /** @var list<ScheduleRoom> */
    public array $rooms;
    /** @var array<string,list<PublicationLink>> Independently readable semantic relation targets only. */
    public array $relations;

    /**
     * @param list<array<string, string|null>> $rules
     * @param array<string, string> $textLocales Effective field languages, including field-wise fallback
     * @param list<Participant> $people
     * @param list<Category> $categories
     * @param list<ScheduleRoom> $rooms
     * @param array<string,list<PublicationLink>> $relations
     */
    public function __construct(
        Identity $id,
        PublicationKind $kind,
        string $type,
        string $version,
        string $title,
        ?string $summary,
        ?string $body,
        string $payload,
        bool $typeAvailable,
        array $rules,
        ?string $eventStatus = null,
        ?string $spokenLocale = null,
        array $textLocales = [],
        ?string $website = null,
        ?Location $location = null,
        array $people = [],
        array $categories = [],
        array $rooms = [],
        bool $personallyStartable = false,
        ?CollectionPeriod $period = null,
        ?string $liveStreamUrl = null,
        array $relations = [],
        ?string $slug = null,
    ) {
        if (null !== $website) {
            new PublicationWebsite($website);
        }
        $this->id = $id;
        $this->kind = $kind;
        $this->type = $type;
        $this->version = $version;
        $this->title = $title;
        $this->slug = $slug;
        $this->summary = $summary;
        $this->body = $body;
        $this->payload = $payload;
        $this->typeAvailable = $typeAvailable;
        $this->personallyStartable = $typeAvailable && $personallyStartable;
        $this->period = $period;
        $this->liveStreamUrl = $liveStreamUrl;
        $this->rules = $rules;
        $this->textLocales = $textLocales;
        $this->website = $website;
        $this->location = $location;
        $this->people = $people;
        $this->categories = $categories;
        $this->rooms = $rooms;
        $this->relations = $relations;
        $this->details = null === $eventStatus ? null : new ContentDetails($eventStatus, $spokenLocale);
    }
}
