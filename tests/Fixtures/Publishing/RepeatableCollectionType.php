<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\CollectionTypeProvider;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;

/** Repeatable-child capability fixture. Installed extension coverage uses the separate learning example. */
final class RepeatableCollectionType implements CollectionTypeProvider
{
    public int $memberValidations = 0;
    private ?MemberValidationContext $lastMemberContext = null;

    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.repeatable',
            PublicationKind::Collection,
            'urn:example:repeatable:1',
            'collection.create',
            'calendar.manage',
            'collection.publish',
            allowsRepeatedChild: true,
        );
    }

    public function schemas(): iterable
    {
        yield '{"$schema":"https://json-schema.org/draft/2020-12/schema","$id":"urn:example:repeatable:1","type":"object","properties":{"schema":{"const":"urn:example:repeatable:1"},"data":{"type":"object","additionalProperties":false}},"required":["schema","data"],"additionalProperties":false}';
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return [];
    }

    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        $this->lastMemberContext = $context;
        ++$this->memberValidations;

        return [];
    }

    public function memberContext(): ?MemberValidationContext
    {
        return $this->lastMemberContext;
    }
}
