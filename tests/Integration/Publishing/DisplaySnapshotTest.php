<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

final class DisplaySnapshotTest extends TestCase
{
    /** @return array<string,array{bool}> */
    public static function actors(): array
    {
        return ['anonymous publication revocation' => [false], 'authenticated account revocation' => [true]];
    }

    public function testOrdinaryEntryAndNativeSearchUseNonlockingAutocommitSelects(): void
    {
        $s = new PublicationScenario();
        $connection = null;
        try {
            $id = $s->event('ordinary-read-sql')->id;
            $queries = new class extends AbstractLogger {
                /** @var list<string> */
                public array $statements = [];
                public ?Connection $connection = null;

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    if (isset($context['sql']) && \is_string($context['sql'])) {
                        if (null !== $this->connection) {
                            self::assertAutocommit($this->connection);
                        }
                        $this->statements[] = $context['sql'];
                    }
                }

                private static function assertAutocommit(?Connection $connection): void
                {
                    TestCase::assertNotNull($connection);
                    TestCase::assertFalse($connection->isTransactionActive());
                }
            };
            $connection = SyntheticDatabase::connect(queryGate: $queries);
            $queries->connection = $connection;
            $factory = new CoreServices($connection, $s->accounts->clock);
            self::assertNotNull($factory->resources()->entries->get($s->owner, $id));
            self::assertCount(
                1,
                $factory
                    ->catalogueReader(str_repeat('ordinary-native-sql-', 3))
                    ->read($s->owner, new CatalogueQuery('Invented', kind: 'content'))->items,
            );
            self::assertNotEmpty($queries->statements);
            foreach ($queries->statements as $sql) {
                self::assertDoesNotMatchRegularExpression(
                    '/\b(?:FOR UPDATE|FOR SHARE|LOCK IN SHARE MODE|START TRANSACTION|SET TRANSACTION)\b/i',
                    $sql,
                );
            }
        } finally {
            $connection?->close();
            $s->connection->close();
        }
    }

    public function testProjectionMaintenanceLeavesIndependentAccountReadsAvailable(): void
    {
        $s = new PublicationScenario();
        try {
            $root = $s->calendar('narrow-maintenance')->id;
            $s->connection->executeStatement('UPDATE read_freshness SET maintenance=1 WHERE id=1');
            $account = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->current(
                $s->owner,
            );
            self::assertSame((string) $s->owner->id, (string) $account->id);
            $this->expectExceptionMessage('installation.read_freshness_maintenance');
            (new CoreServices($s->connection, $s->accounts->clock))
                ->collectionOccurrences(str_repeat('narrow-maintenance-key-', 3))->read(
                    null,
                    $root,
                    new OccurrenceQuery('2026-11-01', '2026-11-10'),
                );
        } finally {
            $s->connection->close();
        }
    }

    public function testProfileVisibilityAndNewPrivateFieldsAreCheckedInTheirSelect(): void
    {
        $s = new PublicationScenario();
        $connection = null;
        try {
            $accounts = (new CoreServices($s->connection, $s->accounts->clock))->resources()->accounts;
            $accounts->update(
                $s->owner,
                $s->owner->id,
                $accounts->currentVersion($s->owner, $s->owner->id)->version,
                AccountPatch::empty()->withProfileVisibility('public')->withBiography('Public biography'),
            );
            $entered = false;
            $gate = new InstallationQueryGate(function () use ($s, $accounts, &$entered): void {
                $accounts->update(
                    $s->owner,
                    $s->owner->id,
                    $accounts->currentVersion($s->owner, $s->owner->id)->version,
                    AccountPatch::empty()->withProfileVisibility('private')->withBiography(
                        'Private concurrent biography',
                    ),
                );
                $entered = true;
            }, 'SELECT display_name,biography,website FROM account');
            $connection = SyntheticDatabase::connect(queryGate: $gate);
            $reader = (new CoreServices($connection, $s->accounts->clock))->resources()->accounts;
            self::assertNull($reader->profile(null, $s->owner->id));
            self::assertTrue($entered);
            self::assertNull($reader->profile(null, $s->owner->id));
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection?->close();
            $s->connection->close();
        }
    }

    #[DataProvider('actors')]
    public function testRevokedFieldsAreOmittedAndTheNextRequestEnforcesAccountRevocation(bool $authenticated): void
    {
        $s = new PublicationScenario();
        $readerConnection = null;
        try {
            $factory = new CoreServices($s->connection, $s->accounts->clock);
            $api = $factory->resources();
            $event = $s->event('snapshot-event')->id;
            $root = $s->calendar('snapshot-calendar')->id;
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($root, $event),
                $s->version($root),
            );
            $actor = $authenticated ? $s->owner : null;
            $query = new OccurrenceQuery('2026-11-01', '2026-11-10');
            $key = str_repeat('ordinary-display-snapshot-', 3);
            $before = $factory->collectionOccurrences($key)->read($actor, $root, $query);
            self::assertCount(1, $before->items);
            $changed = false;
            $gate = new InstallationQueryGate(function () use ($s, $api, $event, $authenticated, &$changed): void {
                $api->entries->update(
                    $s->owner,
                    $event,
                    $s->version($event),
                    EntryPatch::in('en')->withTitle('After snapshot')
                        ->withFixedTime(FixedTimeDefinition::date('2026-11-03'))->withVisibility('private'),
                );
                if ($authenticated) {
                    InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])->logoutEverywhere(
                        $s->owner,
                    );
                }
                $changed = true;
            }, 'SELECT publication_id,locale,title');
            $readerConnection = SyntheticDatabase::connect(queryGate: $gate);
            $reader = (new CoreServices($readerConnection, $s->accounts->clock))->collectionOccurrences($key);
            $page = $reader->read($actor, $root, $query);
            self::assertTrue($changed, 'The actual writer and revocation must commit before display hydration.');
            self::assertCount(
                0,
                $page->items,
                'A SELECT must not expose text written after the admitted public access revision was revoked.',
            );
            self::assertFalse($readerConnection->isTransactionActive());
            if ($authenticated) {
                $this->expectException(AuthenticationFailed::class);
            }
            $next = $reader->read($actor, $root, $query);
            self::assertCount(0, $next->items);
        } finally {
            $readerConnection?->close();
            $s->connection->close();
        }
    }

    public function testAConcurrentOrdinaryEditCommitsDuringTheReadAndCanAppearInItsFields(): void
    {
        $s = new PublicationScenario();
        $connection = null;
        try {
            $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
            $event = $s->event('autocommit-event')->id;
            $root = $s->calendar('autocommit-calendar')->id;
            $api->collections->attach(
                $s->owner,
                Identity::create(),
                new MembershipDraft($root, $event),
                $s->version($root),
            );
            $entered = false;
            $reader = new class {
                public ?Connection $connection = null;
            };
            $gate = new InstallationQueryGate(function () use ($s, $api, $event, $reader, &$entered): void {
                $connection = $reader->connection;
                self::assertNotNull($connection);
                self::assertFalse($connection->isTransactionActive());
                $api->entries->update(
                    $s->owner,
                    $event,
                    $s->version($event),
                    EntryPatch::in('en')->withTitle('Current concurrent title'),
                );
                $entered = true;
            }, 'SELECT publication_id,locale,title');
            $connection = SyntheticDatabase::connect(queryGate: $gate);
            $reader->connection = $connection;
            $page = (new CoreServices($connection, $s->accounts->clock))
                ->collectionOccurrences(str_repeat('autocommit-fields-', 3))
                ->read(null, $root, new OccurrenceQuery('2026-11-01', '2026-11-10'));
            self::assertTrue($entered);
            self::assertSame(['Current concurrent title'],
                array_map(static fn($item): string => $item->publication->title, $page->items));
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection?->close();
            $s->connection->close();
        }
    }
}
