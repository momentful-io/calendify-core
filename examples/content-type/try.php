<?php

declare(strict_types=1);

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Example\Learning\LessonType;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/src/LessonType.php';

$type = new LessonType();
$publisher = Identity::create();
$context = new ValidationContext(Identity::create(), $publisher);
$summary = $argv[1] ?? null;

foreach (['beginner', 'advanced'] as $difficulty) {
    $draft = PublicationDraft::forType(
        $type,
        $publisher,
        'en',
        'First observation',
        'first-observation',
        data: ['difficulty' => $difficulty],
        time: RelativeTimeDefinition::date(0),
        summary: $summary,
    );
    $violations = $type->validate($draft, $context);
    echo $difficulty, ' -> ', $violations[0]->code ?? 'OK', PHP_EOL;
}
