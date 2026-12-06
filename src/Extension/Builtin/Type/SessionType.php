<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Type;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;

/** Supplied schedule-context session descriptor and validation. */
final class SessionType implements ContentTypeProvider
{
    /** Stable installed key of this supplied type. */
    public const string KEY = 'calendify.session';

    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            self::KEY,
            PublicationKind::Entry,
            'urn:calendify:payload:content-session:1',
            'session.create_in_schedule',
            'session.manage',
            'session.publish',
            linkAction: 'session.link.edit',
            locationAction: 'session.location.edit',
            personAction: 'session.people.edit',
            personRoles: ['speaker'],
            categoryAction: 'session.categories.edit',
            contextType: ScheduleType::KEY,
        );
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/content-session-1.schema.json');
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        $payload = json_decode($draft->payload, true, flags: \JSON_THROW_ON_ERROR);
        if (isset($payload['data']['recordingUrl'])) {
            new PublicationWebsite((string) $payload['data']['recordingUrl']);
        }
        if (null === $draft->time) {
            return $context->hasAuthoredTime
                ? []
                : [
                    new Violation(
                        'time.required', 'time', 'validation.time_required',
                    ),
                ];
        }
        $time = $draft->time instanceof FixedTimeDefinition ? $draft->time->columns() : [];

        return 'zoned' !== ($time['shape'] ?? null) || null === ($time['local_end'] ?? null)
            ? [new Violation('time.session_requires_clock_bounds', 'time', 'validation.session_time')] : [];
    }
}
