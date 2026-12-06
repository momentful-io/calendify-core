<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Type;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;

/** Supplied absolute-time event descriptor and event-specific validation. */
final class EventType implements ContentTypeProvider
{
    /** Stable installed key of this supplied type. */
    public const string KEY = 'calendify.event';

    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            self::KEY,
            PublicationKind::Entry,
            'urn:calendify:payload:content-event:1',
            'event.create',
            'event.manage',
            'event.publish',
            linkAction: 'event.link.edit',
            locationAction: 'event.location.edit',
            personAction: 'event.people.edit',
            personRoles: ['speaker'],
            categoryAction: 'event.categories.edit',
            supportsRecurrence: true,
        );
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/content-event-1.schema.json');
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        if ($draft->time instanceof RelativeTimeDefinition) {
            return [new Violation('event.absolute_time_required', 'time', 'validation.event_absolute_time')];
        }

        return null === $draft->time && !$context->hasAuthoredTime ? [
            new Violation(
                'time.required',
                'time',
                'validation.time_required',
            ),
        ] : [];
    }
}
