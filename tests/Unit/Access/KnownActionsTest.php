<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Access;

use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EntryType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\ProgrammeType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Access\KnownActions;
use Calendify\Core\Shared\Extension\TypeRegistry;
use PHPUnit\Framework\TestCase;

final class KnownActionsTest extends TestCase
{
    public function testBuiltinRolesUseOnlyCoreActionsAndActionsOfSuppliedTypes(): void
    {
        $listed = [];
        foreach ($this->actions()->list() as $entry) {
            $listed[$entry['action']] = $entry;
        }
        $roleActions = array_unique(array_merge(...array_values(RoleRules::builtins())));
        self::assertSame([], array_values(array_diff($roleActions, array_keys($listed))));
        foreach (CoreAction::cases() as $action) {
            self::assertContains($action->value, $roleActions, $action->value . ' is in no built-in role');
            self::assertNotSame('', $action->description());
        }
    }

    public function testListDescribesCoreActionsAndNamesTheTypesOfDeclaredActions(): void
    {
        $listed = [];
        foreach ($this->actions()->list() as $entry) {
            $listed[$entry['action']] = $entry;
        }
        self::assertSame(CoreAction::RolesManage->description(), $listed['roles.manage']['description']);
        self::assertSame([], $listed['roles.manage']['types']);
        self::assertNull($listed['event.create']['description']);
        self::assertSame([['type' => EventType::KEY, 'purpose' => 'create']], $listed['event.create']['types']);
        self::assertGreaterThan(1, \count($listed['collection.publish']['types']));
        $keys = array_keys($listed);
        $sorted = $keys;
        sort($sorted, \SORT_STRING);
        self::assertSame($sorted, $keys);
    }

    private function actions(): KnownActions
    {
        return new KnownActions(
            new TypeRegistry([
                new CalendarType(),
                new EventType(),
                new ScheduleType(),
                new SessionType(),
                new ProgrammeType(),
                new EntryType(),
            ]),
        );
    }
}
