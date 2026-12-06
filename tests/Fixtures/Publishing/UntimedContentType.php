<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;

/** Valid optional-time extension fixture for undated catalogue identities. */
final class UntimedContentType implements ContentTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.untimed',
            PublicationKind::Entry,
            'urn:example:untimed:1',
            'event.create',
            'event.manage',
            'event.publish',
        );
    }

    public function schemas(): iterable
    {
        yield '{"$schema":"https://json-schema.org/draft/2020-12/schema","$id":"urn:example:untimed:1","type":"object","properties":{"schema":{"const":"urn:example:untimed:1"},"data":{"type":"object","additionalProperties":false}},"required":["schema","data"],"additionalProperties":false}';
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return [];
    }
}
