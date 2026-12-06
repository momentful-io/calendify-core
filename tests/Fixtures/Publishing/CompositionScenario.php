<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\Publishing\Dto\MembershipChangeResult;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;

/** Composition policy fixture, not the independent installed learning-series/lesson package. */
final readonly class CompositionScenario
{
    public PublicationScenario $base;
    public RepeatableCollectionType $provider;
    public TypeRegistry $types;
    public Memberships $members;

    public function __construct()
    {
        $this->base = new PublicationScenario();
        $this->provider = new RepeatableCollectionType();
        $this->types = new TypeRegistry([new CalendarType(), new EventType(), $this->provider]);
        $this->members = InjectedServices::make(
            Memberships::class,
            [$this->base->connection, $this->base->accounts->clock, $this->types],
        );
    }

    /** @return list<Identity> */
    public function chain(int $edges): array
    {
        $nodes = [];
        for ($index = 0; $index <= $edges; ++$index) {
            $nodes[] = $this->collection('chain-' . $index)->id;
            if ($index > 0) {
                $this->attach($nodes[$index - 1], $nodes[$index]);
            }
        }

        return $nodes;
    }

    public function collection(string $slug): PublicationRevision
    {
        return InjectedServices::make(
            Publications::class,
            [$this->base->connection, $this->base->accounts->clock, $this->types],
        )->create(
            $this->base->owner,
            new PublicationDraft(
                $this->base->publisher,
                'example.repeatable',
                'en',
                'Invented composition',
                $slug,
                '{"schema":"urn:example:repeatable:1","data":{}}',
                'public',
                'published',
            ),
        );
    }

    public function attach(Identity $parent, Identity $child, ?int $days = null): MembershipChangeResult
    {
        return $this->members->attach(
            $this->base->owner,
            Identity::create(),
            new MembershipDraft($parent, $child, offsetDays: $days),
            $this->base->version($parent),
        );
    }
}
