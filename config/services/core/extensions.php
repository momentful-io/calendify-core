<?php

declare(strict_types=1);
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EntryType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\ProgrammeType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Supplied content types and time-rule providers with their registries. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services->set('calendify.core.extension.builtin.type.eventtype', EventType::class)->tag('calendify.type');
    $services
        ->set('calendify.core.extension.builtin.type.calendartype', CalendarType::class)->tag('calendify.type');
    $services
        ->set('calendify.core.extension.builtin.type.scheduletype', ScheduleType::class)
        ->tag('calendify.type');
    $services
        ->set('calendify.core.extension.builtin.type.sessiontype', SessionType::class)->tag(
            'calendify.type',
        );
    $services
        ->set('calendify.core.extension.builtin.type.programmetype', ProgrammeType::class)
        ->tag('calendify.type');
    $services
        ->set('calendify.core.extension.builtin.type.entrytype', EntryType::class)->tag(
            'calendify.type',
        );
    $services
        ->set('calendify.core.shared.extension.typeregistry', TypeRegistry::class)->args(
            [
                '$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(
                    'calendify.type',
                ),
                '$recurrenceFrequencies' => $config['recurrence']['frequencies'],
                '$recurrenceByType' => $config['recurrence']['by_type'],
            ],
        );
    $services
        ->set('calendify.core.extension.builtin.time.fixedruleprovider', FixedRuleProvider::class)->tag(
            'calendify.time_rule',
        );
    $services
        ->set(
            'calendify.core.extension.builtin.time.relativeruleprovider',
            RelativeRuleProvider::class,
        )->tag('calendify.time_rule');
    $services
        ->set(
            'calendify.core.extension.builtin.time.recurrenceruleprovider',
            RecurrenceRuleProvider::class,
        )->tag('calendify.time_rule');
    $services
        ->set('calendify.core.module.time.ruleregistry', RuleRegistry::class)->args(
            [
                '$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(
                    'calendify.time_rule',
                ),
            ],
        );
};
