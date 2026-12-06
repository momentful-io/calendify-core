<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Contract\Type\CollectionTypeProvider;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;

/** Structural synthetic programme; supports synthetic public authoring. */
final class StartableType implements CollectionTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.programme',
            PublicationKind::Collection,
            'urn:example:payload:programme:1',
            'collection.create',
            'calendar.manage',
            'collection.publish',
            allowsRepeatedChild: true,
            personallyStartable: true,
        );
    }

    public function schemas(): iterable
    {
        foreach ((new CalendarType())->schemas() as $schema) {
            yield str_replace(
                'urn:calendify:payload:collection-calendar:1',
                'urn:example:payload:programme:1',
                $schema,
            );
        }
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return (new CalendarType())->validate($draft, $context);
    }

    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        return [];
    }
}
