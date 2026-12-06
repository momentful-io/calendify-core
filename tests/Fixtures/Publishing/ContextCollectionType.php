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

/** Independent test collection declares standard temporal policies; no Core type-name branch. */
final class ContextCollectionType implements CollectionTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.context_collection',
            PublicationKind::Collection,
            'urn:example:context:1',
            'schedule.create_for_event',
            'calendar.manage',
            'collection.publish',
            contextType: 'calendify.event',
            resolveRelativeFromContext: true,
            derivePeriodFromMembers: true,
        );
    }

    public function schemas(): iterable
    {
        yield '{"$schema":"https://json-schema.org/draft/2020-12/schema","$id":"urn:example:context:1","type":"object","properties":{"schema":{"const":"urn:example:context:1"},"data":{"type":"object","additionalProperties":false}},"required":["schema","data"],"additionalProperties":false}';
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return (new CalendarType())->validate($draft, $context);
    }

    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        return PublicationKind::Collection === $context->childType->kind ? [] : (new CalendarType())->validateMember($draft, $context);
    }
}
