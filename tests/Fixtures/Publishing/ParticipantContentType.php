<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;

/** Independent capability fixture, not a delivered session type or installed extension qualification. */
final class ParticipantContentType implements ContentTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.panel', PublicationKind::Entry, 'urn:example:panel:1', 'event.create', 'event.manage', 'event.publish',
            personAction: 'example.people.edit', personRoles: ['speaker', 'example.host'],
        );
    }

    public function schemas(): iterable
    {
        yield '{"$schema":"https://json-schema.org/draft/2020-12/schema","$id":"urn:example:panel:1","type":"object","properties":{"schema":{"const":"urn:example:panel:1"},"data":{"type":"object","additionalProperties":false}},"required":["schema","data"],"additionalProperties":false}';
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return 'published' === $draft->state && [] === ($draft->people->entries ?? [])
            ? [new Violation('person.required', 'people', 'validation.person_required')] : [];
    }
}
