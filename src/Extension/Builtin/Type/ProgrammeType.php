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

/** Reusable composition; personal dates live only on independent programme runs. */
final class ProgrammeType implements CollectionTypeProvider
{
    /** Stable installed key of this supplied type. */
    public const string KEY = 'calendify.programme';

    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            self::KEY,
            PublicationKind::Collection,
            'urn:calendify:payload:collection-programme:1',
            'programme.create',
            'programme.manage',
            'collection.publish',
            allowsRepeatedChild: true,
            personallyStartable: true,
            categoryAction: 'programme.categories.edit',
        );
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/collection-programme-1.schema.json');
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return (new CalendarType())->validate($draft, $context);
    }

    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        if (PublicationKind::Collection === $context->childType->kind) {
            return $context->childType->personallyStartable
                ? []
                : [
                    new Violation(
                        'membership.programme_requires_startable_collection', 'child', 'validation.programme_member',
                    ),
                ];
        }
        if ([] === $context->childTimeShapes) {
            return [new Violation('membership.programme_requires_time', 'child', 'validation.programme_member')];
        }
        if ([] !== array_diff($context->childTimeShapes, ['relative'])
            && (0 !== ($draft->offsetDays ?? 0)
                || 0 !== ($draft->offsetSeconds ?? 0))) {
            return [new Violation('membership.absolute_offset_unsupported', 'child', 'validation.programme_member')];
        }

        return [];
    }
}
