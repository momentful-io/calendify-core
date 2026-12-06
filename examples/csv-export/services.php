<?php

declare(strict_types=1);

use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;
use Calendify\Example\Csv\CanonicalLinks;
use Calendify\Example\Csv\CsvFormatter;
use Calendify\Example\Csv\ExportController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

require_once __DIR__ . '/src/CanonicalLinks.php';
require_once __DIR__ . '/src/CsvFormatter.php';
require_once __DIR__ . '/src/ExportController.php';

return static function (ContainerConfigurator $container): void {
    $container->extension('calendify_core', ['exports' => ['enabled' => true]]);
    $services = $container->services();
    $services
        ->set('example.canonical_links', Closure::class)->file(__DIR__ . '/src/CanonicalLinks.php')->factory(
            [CanonicalLinks::class, 'callback'],
        );
    $services
        ->set(CalendarFormatter::class)->autoconfigure(false)->args([service('example.canonical_links')])->tag(
            'calendify.export_formatter',
        );
    $services
        ->set(CsvFormatter::class)->file(__DIR__ . '/src/CsvFormatter.php')->autoconfigure(false)->tag(
            'calendify.export_formatter',
        );
    $services
        ->set(ExportController::class)->file(__DIR__ . '/src/ExportController.php')->autowire()->tag(
            'controller.service_arguments',
        );
};
