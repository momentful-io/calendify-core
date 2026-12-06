<?php

declare(strict_types=1);

namespace Calendify\Example\Learning;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;
use RuntimeException;

/** A relative lesson; Core owns common publication rules and resolves each learner's dates. */
final class LessonType implements ContentTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'example.lesson', PublicationKind::Entry, 'urn:example.lesson:1',
            'example.lesson.create', 'example.lesson.manage', 'example.lesson.publish',
        );
    }

    public function schemas(): iterable
    {
        yield file_get_contents(\dirname(__DIR__) . '/schema/lesson.json')
            ?: throw new RuntimeException(
                'Example lesson schema is missing.',
            );
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        $data = json_decode($draft->payload, true, flags: \JSON_THROW_ON_ERROR)['data'];
        $violations = [];
        if (!$draft->time instanceof RelativeTimeDefinition && !(null === $draft->time && $context->hasAuthoredTime)) {
            $violations[] = new Violation(
                'lesson.relative_time_required',
                'time',
                'example.lesson.relative_time_required',
            );
        }
        if ('advanced' === $data['difficulty'] && (null === $draft->summary || '' === trim($draft->summary))) {
            $violations[] = new Violation(
                'lesson.advanced_summary_required',
                'summary',
                'example.lesson.advanced_summary_required',
            );
        }

        return $violations;
    }
}
