<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Importing\ImportItems;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Actual Core operations from trusted invented assertions, without HTTP middleware. */
final class ClientAuthorityTest extends TestCase
{
    private PublicationScenario $base;
    private ClientAuthorityScenario $client;
    private RecordingOperationLogger $logs;

    /** @return iterable<string, array{string}> */
    public static function invalidCredentials(): iterable
    {
        foreach (['missing', 'revoked', 'expired', 'empty', 'deleted', 'key epoch', 'account epoch'] as $value) {
            yield $value => [$value];
        }
    }

    public function testTwoCredentialsOnOneAccountHaveIndependentActionsAndPublicationScopes(): void
    {
        $first = $this->base->event('first');
        $second = $this->base->event('second');
        $read = $this->client->credential(['publication.read'], publication: $first->id);
        $edit = $this->client->credential(['event.manage'], publication: $second->id);
        self::assertSame((string) $read->id, (string) $edit->id);
        self::assertNotNull($this->base->publications->get($read, $first->id));
        self::assertNull($this->base->publications->get($read, $second->id));
        self::assertNull($this->base->publications->get($edit, $first->id));
        self::assertNull($this->base->publications->get($edit, $second->id));
        $edits = $this->edits();
        $this->denied(
            fn() => $edits->update($read, $first->id, '1', EntryPatch::in('en')->withTitle('Read key must not write')),
        );
        $this->denied(fn() => $edits->update($edit, $first->id, '1', EntryPatch::in('en')->withTitle('Other scope')),
            'resource.not_found');
        self::assertSame(
            '2',
            $edits->update($edit, $second->id, '1', EntryPatch::in('en')->withTitle('Scoped edit'))->version,
        );
        $events = $this->logs->matching('publication.update');
        self::assertCount(1, $events);
        self::assertSame((string) $edit->clientCredential, $events[0]['credential']);
        self::assertSame((string) $second->id, $events[0]['resource']);
    }

    private function edits(): PublicationEdits
    {
        return InjectedServices::make(
            PublicationEdits::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
    }

    private function denied(callable $operation, string $code = 'access.denied'): void
    {
        try {
            $operation();
            self::fail('Current credential limits must constrain the actual Core operation.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testPublisherScopeAppliesEvenToPublicAndRegisteredReadsAndPublisherMetadata(): void
    {
        $inside = $this->base->event();
        $other = InjectedServices::make(Accounts::class, [$this->base->connection, $this->base->accounts->clock])
            ->createManaged($this->base->owner, 'Other publisher', 'public');
        $outside = $this->base->publications->create($this->base->owner, $this->draft($other->id, 'outside'));
        $key = $this->client->credential(['publication.read', 'publisher.read']);
        self::assertNotNull($this->base->publications->get($key, $inside->id));
        self::assertNull($this->base->publications->get($key, $outside->id));
        $publishingAccounts = InjectedServices::make(
            Accounts::class,
            [$this->base->connection, $this->base->accounts->clock],
        );
        self::assertNull($publishingAccounts->profile($key, $other->id));
        self::assertNotNull($publishingAccounts->profile(null, $other->id));
        $this
            ->edits()->update(
                $this->base->owner,
                $outside->id,
                '1',
                EntryPatch::in('en')->withVisibility('registered')->withState('published'),
            );
        self::assertNull($this->base->publications->get($key, $outside->id));
        $this->denied(
            fn() => $publishingAccounts->update(
                $key,
                $other->id,
                '1',
                AccountPatch::empty()->withDisplayName('Outside'),
            ),
            'resource.not_found',
        );
    }

    private function draft(Identity $publisher, string $slug): PublicationDraft
    {
        return new PublicationDraft(
            $publisher,
            'calendify.event',
            'en',
            'Invented machine event',
            $slug,
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            'published',
            FixedTimeDefinition::date('2026-11-01'),
        );
    }

    public function testPrivateReadNeedsBothCredentialPermissionAndCurrentRoleAndManageNeverImpliesRead(): void
    {
        $target = $this->base->event(visibility: 'private');
        $public = $this->client->credential(['publication.read']);
        $private = $this->client->credential(['publication.read_private']);
        self::assertNull($this->base->publications->get($public, $target->id));
        self::assertNotNull($this->base->publications->get($private, $target->id));
        $this->removeConfiguredAction('publication.read_private');
        self::assertNull($this->base->publications->get($private, $target->id));
    }

    /** Removes one action from this synthetic deployment policy without a SQL policy store. */
    private function removeConfiguredAction(string $action): void
    {
        $rules = FixturePolicies::roles($this->base->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        foreach ($rules->keys() as $key) {
            $rules->define($key, array_values(array_diff($rules->permissions($key), [$action])));
        }
    }

    public function testExactActionCaseAndCurrentRoleIntersectionProtectWrites(): void
    {
        $target = $this->base->event();
        $wrongCase = $this->client->credential(['Event.manage']);
        $edit = $this->client->credential(['event.manage']);
        $this->denied(fn() => $this
            ->edits()->update($wrongCase, $target->id, '1', EntryPatch::in('en')->withTitle('Case mismatch')),
            'resource.not_found');
        $this->removeConfiguredAction('event.manage');
        $this->denied(fn() => $this
            ->edits()->update($edit, $target->id, '1', EntryPatch::in('en')->withTitle('Role revoked')),
            'resource.not_found');
        self::assertSame('1', $this->base->version($target->id));
    }

    public function testMachineAndHumanBindingsCannotBeSwappedOrUsedForPersonalAndGlobalOperations(): void
    {
        $target = $this->base->event();
        $key = $this->client->credential(['publication.read', 'roles.manage', 'publisher.create']);
        $this->denied(
            fn() => $this->base->publications->get(
                new AuthenticatedAccount($key->id, $key->securityVersion),
                $target->id,
            ),
            'authentication.no_longer_valid',
        );
        $this->denied(
            fn() => $this->base->publications->get(
                new AuthenticatedAccount(
                    $this->base->owner->id,
                    $this->base->owner->securityVersion,
                    $key->clientCredential,
                ),
                $target->id,
            ),
            'authentication.no_longer_valid',
        );
        $this->denied(fn() => (new CoreServices($this->base->connection, $this->base->accounts->clock))
            ->personalMarks()->has($key, $target->id, 'like'), 'selection.interactive_owner_required');
        $this->denied(
            fn() => InjectedServices::make(Accounts::class, [$this->base->connection, $this->base->accounts->clock])
                ->current($key),
            'authentication.no_longer_valid',
        );
        $this->denied(
            fn() => InjectedServices::make(Accounts::class, [$this->base->connection, $this->base->accounts->clock])
                ->logoutEverywhere($key),
            'authentication.no_longer_valid',
        );
        $this->denied(fn() => (new CoreServices($this->base->connection, $this->base->accounts->clock))
            ->roleDefinitions()->page($key));
        $this->denied(
            fn() => InjectedServices::make(Accounts::class, [$this->base->connection, $this->base->accounts->clock])
                ->createManaged($key, 'Cannot create personal publisher'),
        );
    }

    #[DataProvider('invalidCredentials')]
    public function testMissingRevokedExpiredEmptyDeletedAndStaleCredentialsRefuseCurrentOperations(string $change,
    ): void {
        $target = $this->base->event();
        $key = $this->client->credential(['event.manage']);
        $id = $key->clientCredential?->bytes();
        match ($change) {
            'missing' => $key = new AuthenticatedAccount($key->id, $key->securityVersion, Identity::create()),
            'revoked' => $this->base->connection->executeStatement(
                'UPDATE api_client_credential SET revoked_at=UTC_TIMESTAMP(6)',
            ),
            'expired' => $this->base->connection->executeStatement(
                "UPDATE api_client_credential SET expires_at='2026-10-25 12:00:01'",
            ),
            'empty' => $this->base->connection->executeStatement('DELETE FROM api_client_scope'),
            'deleted' => $this->base->connection->executeStatement('DELETE FROM api_client_credential'),
            'key epoch' => $this->base->connection->executeStatement(
                'UPDATE api_client_credential SET security_version=security_version+1',
            ),
            'account epoch' => $this->base->connection->executeStatement(
                'UPDATE account SET security_version=security_version+1 WHERE public_uuid=?',
                [$key->id->bytes()],
                [ParameterType::BINARY],
            ),
            default => throw new LogicException('test.unknown_mutation'),
        };
        self::assertNotNull($id);
        $this->denied(fn() => $this
            ->edits()->update($key, $target->id, '1', EntryPatch::in('en')->withTitle('Invalid key')),
            'authentication.no_longer_valid');
        self::assertSame('1', $this->base->version($target->id));
    }

    public function testExpiryUsesCurrentDatabaseUtcRatherThanTheOldTrustedAssertionOrApplicationClock(): void
    {
        $target = $this->base->event();
        $key = $this->client->credential(['event.manage']);
        $this->base->connection->executeStatement('SET timestamp=1792929600.000000');
        $this->base->connection->executeStatement(
            "UPDATE api_client_credential SET expires_at='2026-10-25 12:00:01.000000'",
        );
        self::assertSame(
            '2',
            $this
                ->edits()->update($key, $target->id, '1', EntryPatch::in('en')->withTitle('Before expiry'))->version,
        );
        $this->base->connection->executeStatement('SET timestamp=1792929601.000000');
        $this->denied(fn() => $this
            ->edits()->update($key, $target->id, '2', EntryPatch::in('en')->withTitle('At expiry')),
            'authentication.no_longer_valid');
        self::assertSame('2', $this->base->version($target->id));
    }

    public function testMemberChildReadAndImportCreationUseTheCredentialIntersection(): void
    {
        $calendar = $this->base->calendar();
        $event = $this->base->event();
        $manage = $this->client->credential(['calendar.manage']);
        $member = InjectedServices::make(
            Memberships::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $this->denied(
            fn() => $member->attach($manage, Identity::create(), new MembershipDraft($calendar->id, $event->id), '1'),
        );
        $withRead = $this->client->credential(['calendar.manage', 'publication.read']);
        self::assertSame(
            '2',
            $member->attach(
                $withRead,
                Identity::create(),
                new MembershipDraft($calendar->id, $event->id),
                '1',
            )->collectionVersion,
        );
        $sources = InjectedServices::make(ImportSources::class, [$this->base->connection, $this->base->accounts->clock],
        );
        $import = $this->client->credential(['publisher.manage', 'content.import_file', 'event.create', 'event.publish'],
        );
        $source = $sources->register($import, $this->base->publisher, 'machine-source', 'synthetic.nodes:1');
        $item = new ImportPublication('event', '12', $this->draft($this->base->publisher, 'imported'));
        $items = InjectedServices::make(
            ImportItems::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        self::assertTrue($items->apply($import, $source->id, '1', $item)->changed);
        $read = $this->client->credential(['publication.read']);
        $this->denied(fn() => $sources->current($read, $source->id));
        $events = $this->logs->matching('import.item_apply');
        self::assertCount(1, $events);
        self::assertSame((string) $import->clientCredential, $events[0]['credential']);
    }

    public function testDeletingItsOwnPublicationScopeInvalidatesTheCredentialAndRetainsAuditAttribution(): void
    {
        $target = $this->base->event();
        $key = $this->client->credential(['publication.delete'], publication: $target->id);
        $deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        $result = $deletion->deleteMany($key, (new DeletionPlan([(string) $target->id => '1']))->targets);
        self::assertSame([(string) $target->id], $result->deleted);
        self::assertSame(0, (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM api_client_credential'));
        $events = $this->logs->matching('publication.delete');
        self::assertCount(1, $events);
        self::assertSame((string) $key->clientCredential, $events[0]['credential']);
        $this->denied(fn() => $this->base->publications->get($key, $target->id), 'authentication.no_longer_valid');
    }

    public function testDeletionReturnsOnlyCurrentSuccessAndRepeatedKeysSeeAnAbsentTarget(): void
    {
        $target = $this->base->event();
        $delete = $this->client->credential(['publication.delete']);
        $read = $this->client->credential(['publication.read']);
        $plan = new DeletionPlan([(string) $target->id => '1']);
        $deletion = InjectedServices::make(
            PublicationDeletion::class,
            [$this->base->connection, $this->base->accounts->clock, $this->base->types],
        );
        self::assertSame([(string) $target->id], $deletion->deleteMany($delete, $plan->targets)->deleted);
        $connection = SyntheticDatabase::connect();
        try {
            $freshOperation = InjectedServices::make(
                PublicationDeletion::class,
                [$connection, $this->base->accounts->clock, $this->base->types],
            );
            $this->denied(fn() => $freshOperation->deleteMany($delete, $plan->targets), 'resource.not_found');
        } finally {
            $connection->close();
        }
        $this->denied(fn() => $deletion->deleteMany($read, $plan->targets), 'resource.not_found');
    }

    public function testCredentialRevocationCommittedAfterAnEarlierSnapshotStillPreventsTheWrite(): void
    {
        $target = $this->base->event();
        $key = $this->client->credential(['event.manage']);
        $clock = $this->base->accounts->clock;
        $types = $this->base->types;
        $this->base->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function (): string {
                $connection = SyntheticDatabase::connect();
                try {
                    $connection->executeStatement('UPDATE api_client_credential SET revoked_at=UTC_TIMESTAMP(6)');

                    return 'revoked';
                } finally {
                    $connection->close();
                }
            },
            static function (InstallationQueryGate $gate) use ($key, $target, $clock, $types): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                try {
                    InjectedServices::make(PublicationEdits::class, [$connection, $clock, $types])->update(
                        $key,
                        $target->id,
                        '1',
                        EntryPatch::in('en')->withTitle('Stale snapshot must not write'),
                    );

                    return 'written';
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['revoked', 'authentication.no_longer_valid'], $results);
    }

    public function testLateMachineDomainFailureRollsBackMutationAndKeepsCredentialState(): void
    {
        $target = $this->base->event();
        $key = $this->client->credential(['event.manage']);
        $before = $this->base->connection->fetchAllAssociative('SELECT * FROM api_client_credential');
        $this->base->connection->executeStatement(
            "CREATE TRIGGER invented_client_text_failure BEFORE UPDATE ON publication_text FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented client text failure'",
        );
        try {
            $this->edits()->update($key, $target->id, '1', EntryPatch::in('en')->withTitle('Must roll back'));
            self::fail('A domain failure must roll back the whole operation.');
        } catch (DatabaseException) {
            self::assertSame('1', $this->base->version($target->id));
            self::assertSame('Invented event', $this->base->publications->get(null, $target->id)?->title);
            self::assertSame(
                $before,
                $this->base->connection->fetchAllAssociative('SELECT * FROM api_client_credential'),
            );
            self::assertSame([], $this->logs->matching('publication.update'));
        } finally {
            $this->base->connection->executeStatement('DROP TRIGGER invented_client_text_failure');
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->base = new PublicationScenario($this->logs);
        $this->client = new ClientAuthorityScenario($this->base, [
            'event.create',
            'event.manage',
            'event.publish',
            'calendar.manage',
            'publication.delete',
            'publication.read_private',
            'publisher.read_private',
            'publisher.manage',
            'content.import_file',
            'roles.manage',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
    }
}
