<?php

declare(strict_types=1);

use Calendify\Core\Api\IdentityAccess\RoleAssignmentsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\PersonalUse\ProgrammeRunsInterface;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Api\Publishing\Value\Publication\PublishingState;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Example\Learning\LearningProgrammeType;
use Calendify\Example\Learning\LessonType;

require_once __DIR__ . '/src/LearningProgrammeType.php';
require_once __DIR__ . '/src/LessonType.php';

// Trusted application code supplies current actors and an existing publishing account.
// Every API call is its own Core operation; this demonstration is not one atomic import.
return [
    'grant' => static function (
        RoleAssignmentsInterface $roles,
        AuthenticatedAccount $administrator,
        Identity $author,
        Identity $publisher,
    ): Identity {
        $role = $roles->named($administrator, 'example.learning_author');

        return $roles->assign($administrator, $author, $role['id'], $role['version'], RoleScope::publisher($publisher));
    },
    'create' => static function (
        CollectionApiInterface $collections,
        EntryApiInterface $entries,
        ProgrammeRunsInterface $runs,
        AuthenticatedAccount $author,
        Identity $publisher,
    ): array {
        $programme = $collections->create(
            $author,
            PublicationDraft::forType(
                new LearningProgrammeType(),
                $publisher,
                'en',
                'Observation course',
                'observation-course',
                data: ['label' => 'Observation basics', 'objective' => 'Record and compare two observations.'],
                visibility: Visibility::Public,
                state: PublishingState::Published,
            ),
        );
        $lesson = new LessonType();
        $first = $entries->create(
            $author,
            PublicationDraft::forType(
                $lesson,
                $publisher,
                'en',
                'First observation',
                'first-observation',
                data: ['difficulty' => 'beginner'],
                visibility: Visibility::Public,
                state: PublishingState::Published,
                time: RelativeTimeDefinition::date(0),
            ),
        );
        $second = $entries->create(
            $author,
            PublicationDraft::forType(
                $lesson,
                $publisher,
                'en',
                'Compare observations',
                'compare-observations',
                data: ['difficulty' => 'advanced'],
                visibility: Visibility::Public,
                state: PublishingState::Published,
                time: RelativeTimeDefinition::date(2),
                summary: 'Compare the second observation with the first.',
            ),
        );
        $placement = $collections->attach(
            $author,
            Identity::create(),
            new MembershipDraft($programme->id, $first->id, position: 1),
            $programme->version,
        );
        $collections->attach(
            $author,
            Identity::create(),
            new MembershipDraft($programme->id, $second->id, position: 2),
            $placement->collectionVersion,
        );
        $run = $runs->start($author, Identity::create(), $programme->id, '2028-04-10', 'Europe/Lisbon');

        return ['programme' => $programme->id, 'lessons' => [$first->id, $second->id], 'run' => $run];
    },
];
