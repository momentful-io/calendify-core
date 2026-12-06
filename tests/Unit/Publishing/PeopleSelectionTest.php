<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PeopleSelectionTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function badRoles(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => ['Speaker'];
        yield 'space' => ['invited speaker'];
        yield 'overlong' => [str_repeat('a', 97)];
        yield 'non ascii' => ['sprecherä'];
    }

    /** @return iterable<string,array{PublicationKind,?string,list<string>}> */
    public static function badCapabilities(): iterable
    {
        yield 'undeclared roles' => [PublicationKind::Entry, null, ['speaker']];
        yield 'missing roles' => [PublicationKind::Entry, 'example.people.edit', []];
        yield 'collection' => [PublicationKind::Collection, 'example.people.edit', ['speaker']];
        yield 'duplicate' => [PublicationKind::Entry, 'example.people.edit', ['speaker', 'speaker']];
        yield 'invalid role' => [PublicationKind::Entry, 'example.people.edit', ['Speaker']];
    }

    public function testSelectionRetainsOrderingAndDistinctRolesForOnePerson(): void
    {
        $person = Identity::create();
        $first = new PersonAssignment($person);
        $second = new PersonAssignment($person, 'example.host');
        self::assertSame([$second, $first], (new PeopleSelection([$second, $first]))->entries);
        self::assertSame([], (new PeopleSelection())->entries);
        $hundred = array_map(static fn(): PersonAssignment => new PersonAssignment(Identity::create()), range(1, 100));
        self::assertCount(100, (new PeopleSelection($hundred))->entries);
    }

    public function testRepeatedReferenceRoleCannotSilentlyOverwritePosition(): void
    {
        $person = Identity::create();
        $this->expectExceptionMessage('person.duplicate_assignment');
        new PeopleSelection([new PersonAssignment($person), new PersonAssignment($person)]);
    }

    public function testSelectionAdmissionIsBoundedBeforeDatabaseWork(): void
    {
        $this->expectExceptionMessage('person.invalid_selection');
        new PeopleSelection(
            array_map(static fn(): PersonAssignment => new PersonAssignment(Identity::create()), range(1, 101)),
        );
    }

    #[DataProvider('badRoles')]
    public function testRoleHasStableClosedIdentifierSyntax(string $role): void
    {
        $this->expectExceptionMessage('person.invalid_role');
        new PersonAssignment(Identity::create(), $role);
    }

    public function testOptionalTypeCapabilityAcceptsIndependentRoleWithoutCoreEnum(): void
    {
        $type = new TypeDefinition(
            'example.panel', PublicationKind::Entry, 'urn:example:panel:1', 'example.create', 'example.manage', 'example.publish',
            personAction: 'example.people.edit', personRoles: ['example.host', 'speaker'],
        );
        self::assertSame(['example.host', 'speaker'], $type->personRoles);
        self::assertNull(
            (new TypeDefinition(
                'example.basic',
                PublicationKind::Entry,
                'urn:example:basic:1',
                'example.create',
                'example.manage',
                'example.publish',
            ))->personAction,
        );
    }

    /** @param list<string> $roles */
    #[DataProvider('badCapabilities')]
    public function testInconsistentTypeCapabilityCannotBeInstalled(PublicationKind $kind, ?string $action, array $roles): void
    {
        $this->expectExceptionMessage('type.invalid_people_capability');
        new TypeDefinition(
            'example.panel',
            $kind,
            'urn:example:panel:1',
            'example.create',
            'example.manage',
            'example.publish',
            personAction: $action,
            personRoles: $roles,
        );
    }
}
