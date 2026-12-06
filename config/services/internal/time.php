<?php

declare(strict_types=1);

use Calendify\Core\Module\Time\SeriesEvaluator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Private building blocks of this area; they need no configuration. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.time.seriesevaluator', SeriesEvaluator::class)->private()->autowire()->autoconfigure()->args(['$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.time.ruleregistry')]);
};
