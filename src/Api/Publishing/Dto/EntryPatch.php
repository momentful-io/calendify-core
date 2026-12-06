<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Relation\EventRelations;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Shared\Time\LocalTimeResolver;

/** Sparse event/session updates with coupled time and location choices. */
final class EntryPatch
{
    use AuthoredPatchFields;

    private ?string $timezone = null;

    /** Replace one fixed or context-resolved time while binding its optional series and timezone. */
    public function withFixedTime(
        FixedTimeDefinition|ContextTimeInput $time,
        ?Identity $series = null,
        ?string $contextTimezone = null,
    ): static {
        return $this->time($time, $series, $contextTimezone);
    }

    /** Replace the complete coupled time selection on an independent patch. */
    private function time(
        FixedTimeDefinition|RelativeTimeDefinition|ContextTimeInput $time,
        ?Identity $series,
        ?string $contextTimezone,
    ): static {
        if (null !== $contextTimezone) {
            (new LocalTimeResolver())->timezone($contextTimezone);
        }
        $next = $this->changed(['time' => $time]);
        if (null === $series) {
            unset($next->changes['timeSeries']);
        } else {
            $next->changes['timeSeries'] = $series;
        }
        $next->timezone = $contextTimezone;

        return $next;
    }

    /** Replace one relative time while binding its optional series and context timezone. */
    public function withRelativeTime(
        RelativeTimeDefinition $time,
        ?Identity $series = null,
        ?string $contextTimezone = null,
    ): static {
        return $this->time($time, $series, $contextTimezone);
    }

    /** Replace the inline place and discard any earlier reusable-place choice. */
    public function withLocation(LocationDetails $location): static
    {
        $next = $this->changed(['location' => $location]);
        unset($next->changes['locationId']);

        return $next;
    }

    /** Select a reusable place and discard any earlier inline-place choice. */
    public function withExistingLocation(Identity $location): static
    {
        $next = $this->changed(['locationId' => $location]);
        unset($next->changes['location']);

        return $next;
    }

    /** Clear the place regardless of the earlier location choice. */
    public function withoutLocation(): static
    {
        $next = $this->changed(['location' => null]);
        unset($next->changes['locationId']);

        return $next;
    }

    /** Clear every participant assignment. */
    public function withoutPeople(): static
    {
        return $this->withPeople(new PeopleSelection());
    }

    /** Replace the ordered participant selection. */
    public function withPeople(PeopleSelection $people): static
    {
        return $this->changed(['people' => $people]);
    }

    /** Replace the authored external website. */
    public function withWebsite(string $website): static
    {
        return $this->changed(['website' => $website]);
    }

    /** Clear the authored external website. */
    public function withoutWebsite(): static
    {
        return $this->changed(['website' => null]);
    }

    /** Replace the common content details as one value. */
    public function withContentDetails(ContentDetails $details): static
    {
        return $this->changed(['details' => $details]);
    }

    /** Clear both named event-relation kinds. */
    public function withoutRelations(): static
    {
        return $this->withRelations(new EventRelations(array_fill_keys(EventRelations::KINDS, [])));
    }

    /** Replace the explicitly selected event-relation kinds. */
    public function withRelations(EventRelations $relations): static
    {
        return $this->changed(['relations' => $relations]);
    }

    /** Return the timezone bound to the selected time replacement. @internal */
    public function contextTimezone(): ?string
    {
        return $this->timezone;
    }
}
