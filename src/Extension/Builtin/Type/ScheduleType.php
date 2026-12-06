<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Type;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use Calendify\Core\Extension\Contract\Type\CollectionTypeProvider;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;

/** Supplied event-context schedule descriptor and membership rules. */
final class ScheduleType implements CollectionTypeProvider
{
    /** Stable installed key of this supplied type. */
    public const string KEY = 'calendify.schedule';

    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            self::KEY,
            PublicationKind::Collection,
            'urn:calendify:payload:collection-schedule:1',
            'schedule.create_for_event',
            'schedule.manage',
            'collection.publish',
            categoryAction: 'schedule.categories.edit',
            contextType: EventType::KEY,
            roomAction: 'schedule.manage',
            resolveRelativeFromContext: true,
            derivePeriodFromMembers: true,
        );
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/collection-schedule-1.schema.json');
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        $payload = json_decode($draft->payload, true, flags: \JSON_THROW_ON_ERROR);
        if (isset($payload['data']['sourceUrl'])) {
            new PublicationWebsite((string) $payload['data']['sourceUrl']);
        }

        return (new CalendarType())->validate($draft, $context);
    }

    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        if (PublicationKind::Entry !== $context->childType->kind || self::KEY !== $context->childType->contextType
            || null !== $draft->offsetDays
            || null !== $draft->offsetSeconds
            || [] === $context->childTimeShapes
            || [] !== array_diff($context->childTimeShapes, ['zoned'])) {
            return [new Violation('membership.schedule_requires_session', 'child', 'validation.schedule_member')];
        }

        return [];
    }
}
