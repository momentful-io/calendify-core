<?php

declare(strict_types=1);

namespace Calendify\Example\Learning;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\CollectionTypeProvider;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;
use RuntimeException;

/** Structured learning metadata and lesson-only composition over Core's existing personal starts. */
final class LearningProgrammeType implements CollectionTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.learning_programme', PublicationKind::Collection, 'urn:example.learning_programme:1',
            'example.learning.create', 'example.learning.manage', 'example.learning.publish',
            dependencies: ['example.lesson'], personallyStartable: true,
        );
    }

    public function schemas(): iterable
    {
        yield file_get_contents(\dirname(__DIR__) . '/schema/learning-programme.json')
            ?: throw new RuntimeException(
                'Example programme schema is missing.',
            );
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        $data = json_decode($draft->payload, true, flags: \JSON_THROW_ON_ERROR)['data'];
        if (null !== $draft->time || '' === trim($data['label']) || '' === trim($data['objective'])) {
            return [new Violation('learning.invalid_definition', 'payload', 'example.learning.invalid_definition')];
        }

        return [];
    }

    public function validateMember(MembershipDraft $draft, MemberValidationContext $context): array
    {
        if ('example.lesson' !== $context->childType->key || ['relative'] !== $context->childTimeShapes) {
            return [
                new Violation(
                    'learning.relative_lesson_required',
                    'child',
                    'example.learning.relative_lesson_required',
                ),
            ];
        }

        return [];
    }
}
