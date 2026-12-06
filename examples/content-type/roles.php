<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    // access.roles REPLACES the default map. Retain every built-in workflow role below.
    // Add your other host roles here too; no private Core class is used by this example.
    $container->extension('calendify_core', [
        'access' => [
            'roles' => [
                'calendify.administrator' => [
                    'roles.manage',
                    'moderation.hold',
                    'moderation.release',
                    'moderation.status',
                    'category.manage',
                ],
                'calendify.provider' => ['publisher.create'],
                'calendify.publisher_owner' => [
                    'publisher.manage',
                    'publisher.read_private',
                    'publication.read_private',
                    'event.create',
                    'event.manage',
                    'event.publish',
                    'event.link.edit',
                    'event.location.edit',
                    'event.people.edit',
                    'location.manage',
                    'location.use',
                    'person.manage',
                    'person.use',
                    'category.manage',
                    'category.use',
                    'event.categories.edit',
                    'calendar.categories.edit',
                    'collection.create',
                    'calendar.manage',
                    'collection.publish',
                    'publication.delete',
                    'publication.status',
                    'content.import_file',
                    'media.manage',
                    'media.use',
                    'schedule.create_for_event',
                    'schedule.manage',
                    'schedule.categories.edit',
                    'session.create_in_schedule',
                    'session.manage',
                    'session.publish',
                    'session.link.edit',
                    'session.location.edit',
                    'session.people.edit',
                    'session.categories.edit',
                    'programme.create',
                    'programme.manage',
                    'programme.categories.edit',
                    'entry.create',
                    'entry.manage',
                    'entry.publish',
                    'entry.link.edit',
                    'entry.location.edit',
                    'entry.people.edit',
                    'entry.categories.edit',
                ],
                'calendify.moderator_inspector' => ['moderation.inspect'],
                'example.learning_author' => [
                    'example.learning.create',
                    'example.learning.manage',
                    'example.learning.publish',
                    'example.lesson.create',
                    'example.lesson.manage',
                    'example.lesson.publish',
                ],
            ],
        ],
    ]);
};
