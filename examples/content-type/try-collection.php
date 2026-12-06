<?php

declare(strict_types=1);

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Example\Learning\LearningProgrammeType;
use Calendify\Example\Learning\LessonType;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/src/LearningProgrammeType.php';
require __DIR__ . '/src/LessonType.php';

$publisher = Identity::create();
$authority = new ValidationContext(Identity::create(), $publisher);
$programmeType = new LearningProgrammeType();
$programme = PublicationDraft::forType(
    $programmeType,
    $publisher,
    'en',
    'Observation course',
    'observation-course',
    data: ['label' => 'Fieldwork', 'objective' => 'Record two observations.'],
);
$programmeId = Identity::create();

$lesson = new LessonType();
$dayZero = RelativeTimeDefinition::date(0);
$candidates = [
    ['beginner lesson', $lesson, ['difficulty' => 'beginner'], $dayZero],
    ['advanced lesson', $lesson, ['difficulty' => 'advanced'], $dayZero],
    ['calendar event', new EventType(), [], FixedTimeDefinition::date('2028-04-10')],
];

foreach ($candidates as [$title, $type, $data, $time]) {
    $child = PublicationDraft::forType(
        $type,
        $publisher,
        'en',
        $title,
        str_replace(' ', '-', $title),
        data: $data,
        time: $time,
        summary: 'Compare two observations.',
    );
    $placement = new MembershipDraft($programmeId, Identity::create(), position: 1);
    // On attach(), Core supplies the stored type, time shapes and payloads.
    $context = new MemberValidationContext(
        $authority, $type->describe(), $time instanceof RelativeTimeDefinition ? ['relative'] : ['date'],
        $programme->payload, $child->payload,
    );
    $violations = $programmeType->validateMember($placement, $context);
    echo $title, ' -> ', $violations[0]->code ?? 'OK', PHP_EOL;
}
