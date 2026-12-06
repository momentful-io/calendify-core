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
use Calendify\Core\Extension\Contract\Type\Violation;

/** Independent category-consuming fixture, not a production schedule or programme claim. */
final class CategorizedCalendarType implements CollectionTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.categorized',
            PublicationKind::Collection,
            'urn:example:categorized:1',
            'collection.create',
            'calendar.manage',
            'collection.publish',
            categoryAction: 'example.categories.edit',
        );
    }

    public function schemas(): iterable
    {
        yield '{"$schema":"https://json-schema.org/draft/2020-12/schema","$id":"urn:example:categorized:1","type":"object","properties":{"schema":{"const":"urn:example:categorized:1"},"data":{"type":"object","additionalProperties":false}},"required":["schema","data"],"additionalProperties":false}';
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return 'published' === $draft->state && [] === ($draft->categories->entries ?? [])
            ? [new Violation('category.required', 'categories', 'validation.category_required')] : [];
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        return [];
    }
}
