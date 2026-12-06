<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Type;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\CollectionTypeProvider;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;

/** Supplied calendar collection descriptor and placement validation. */
final class CalendarType implements CollectionTypeProvider
{
    /** Stable installed key of this supplied type. */
    public const string KEY = 'calendify.calendar';

    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            self::KEY,
            PublicationKind::Collection,
            'urn:calendify:payload:collection-calendar:1',
            'collection.create',
            'calendar.manage',
            'collection.publish',
            categoryAction: 'calendar.categories.edit',
            supportsRecurrence: true,
        );
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/collection-calendar-1.schema.json');
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return null !== $draft->time ? [
            new Violation(
                'time.not_collection_state', 'time', 'validation.collection_time',
            ),
        ] : [];
    }

    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        if (PublicationKind::Entry !== $context->childType->kind || null !== $draft->offsetDays || null !== $draft->offsetSeconds
            || \in_array('relative', $context->childTimeShapes, true)) {
            return [
                new Violation(
                    'membership.calendar_requires_absolute_content', 'child', 'validation.calendar_member',
                ),
            ];
        }

        return [];
    }
}
