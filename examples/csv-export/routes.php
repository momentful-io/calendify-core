<?php

declare(strict_types=1);

use Calendify\Example\Csv\ExportController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

require_once __DIR__ . '/src/ExportController.php';

return static function (RoutingConfigurator $routes): void {
    $routes
        ->add('example_calendar_csv', '/examples/calendars/{calendar}/export.csv')
        ->controller(ExportController::class)->methods(['GET']);
};
