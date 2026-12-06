<?php

declare(strict_types=1);

use Calendify\Example\Learning\LearningProgrammeType;
use Calendify\Example\Learning\LessonType;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// A real plugin normally supplies Composer PSR-4 autoloading. This standalone recipe is explicit.
require_once __DIR__ . '/src/LessonType.php';
require_once __DIR__ . '/src/LearningProgrammeType.php';

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services
        ->set(LessonType::class)->file(__DIR__ . '/src/LessonType.php')->autoconfigure(false)->tag('calendify.type');
    $services
        ->set(LearningProgrammeType::class)->file(__DIR__ . '/src/LearningProgrammeType.php')->autoconfigure(false)
        ->tag('calendify.type');
};
