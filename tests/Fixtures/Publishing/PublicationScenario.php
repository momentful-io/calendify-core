<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;

/** Actual installer/account/role/publisher operations with invented identities only. */
final class PublicationScenario
{
    public readonly Connection $connection;
    public readonly TestAccounts $accounts;
    public readonly AuthenticatedAccount $admin;
    public readonly AuthenticatedAccount $owner;
    public readonly Identity $publisher;
    public readonly TypeRegistry $types;
    public readonly Publications $publications;

    public function __construct(?LoggerInterface $operationLogger = null)
    {
        $this->connection = SyntheticDatabase::recreate(operationLogger: $operationLogger);
        $this->accounts = new TestAccounts($this->connection);
        $initial = $this->accounts->active('Admin', 'admin@example.invalid');
        $this->admin = InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])
            ->claimFirstAdministrator($initial->id);
        $owner = $this->accounts->active('Owner', 'owner@example.invalid');
        InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock])->assign(
            $this->admin,
            $owner->id,
            $this->role('calendify.provider'),
            $this->accounts->roleVersion($this->role('calendify.provider')),
            RoleScope::global(),
        );
        $this->owner = $this->accounts->login->password('Owner', TestAccounts::PASSWORD, $this->accounts->address);
        $this->publisher = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])
            ->createManaged($this->owner, 'Invented membership publisher')->id;
        $this->types = new TypeRegistry([new EventType(), new CalendarType()]);
        $this->publications = InjectedServices::make(
            Publications::class,
            [$this->connection, $this->accounts->clock, $this->types],
        );
    }

    public function role(string $key): Identity
    {
        return Identity::fromBytes(
            (string) $this->connection->fetchOne('SELECT public_uuid FROM role WHERE role_key=?', [$key]),
        );
    }

    public function event(string $slug = 'event-one', string $visibility = 'public'): PublicationRevision
    {
        return $this->publications->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher,
                'calendify.event',
                'en',
                'Invented event',
                $slug,
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                $visibility,
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
    }

    public function calendar(string $slug = 'calendar-one', string $visibility = 'public'): PublicationRevision
    {
        return $this->publications->create(
            $this->owner,
            new PublicationDraft(
                $this->publisher, 'calendify.calendar', 'en', 'Invented calendar', $slug,
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', $visibility, 'published',
            ),
        );
    }

    public function internal(Identity $uuid): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT id FROM publication WHERE public_uuid=?',
            [$uuid->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function version(Identity $uuid): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT version FROM publication WHERE public_uuid=?',
            [$uuid->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** @param list<string> $actions */
    public function editor(string $name, array $actions): AuthenticatedAccount
    {
        $editor = $this->accounts->active($name, strtolower($name) . '@example.invalid');
        // Custom role definition is fixture preparation; assignment is the real admin operation.
        $role = $this->accounts->role($actions);
        $uuid = Identity::fromBytes(
            (string) $this->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        InjectedServices::make(RoleAssignments::class, [$this->connection, $this->accounts->clock])->assign(
            $this->admin,
            $editor->id,
            $uuid,
            $this->accounts->roleVersion($uuid),
            RoleScope::publisher($this->publisher),
        );

        return $this->accounts->login->password($name, TestAccounts::PASSWORD, $this->accounts->address);
    }
}
