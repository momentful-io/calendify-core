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

/** Independent reusable relative content; each membership retains its own placement identity. */
final class EntryType implements ContentTypeProvider
{
    /** Stable installed key of this supplied type. */
    public const string KEY = 'calendify.entry';

    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            self::KEY,
            PublicationKind::Entry,
            'urn:calendify:payload:content-entry:1',
            'entry.create',
            'entry.manage',
            'entry.publish',
            linkAction: 'entry.link.edit',
            locationAction: 'entry.location.edit',
            personAction: 'entry.people.edit',
            personRoles: ['speaker'],
            categoryAction: 'entry.categories.edit',
        );
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/content-entry-1.schema.json');
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        if ($draft->time instanceof RelativeTimeDefinition || (null === $draft->time && $context->hasAuthoredTime)) {
            return [];
        }

        return [new Violation('entry.relative_time_required', 'time', 'validation.entry_relative_time')];
    }
}
