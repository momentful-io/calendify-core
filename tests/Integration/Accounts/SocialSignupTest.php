<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialEmailPolicy;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderEmailEvidence;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SocialSignupTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private string $logDirectory;
    private JsonFileLogger $logs;

    /** @return iterable<string,array{int}> */
    public static function priorReservationCounts(): iterable
    {
        yield 'ownership keys ahead' => [0];
        yield 'account keys ahead' => [3];
    }

    public function testConcurrentSameProviderIdentityCreatesOneAccountAndAllAttemptsReturnItsCurrentUuid(): void
    {
        $identity = new ProviderIdentity('stable-github', 'same-concurrent-subject');
        $now = $this->accounts->clock->now();
        $this->connection->close();
        $logger = $this->logs;
        $work = static function () use ($identity, $now, $logger): string {
            $connection = SyntheticDatabase::connect(operationLogger: $logger);
            try {
                return (string) InjectedServices::make(
                    SocialSignupWorkflow::class,
                    [$connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
                )->create($identity, $now)->id;
            } finally {
                $connection->close();
            }
        };
        $results = ParallelWorkers::run([$work, $work, $work]);
        self::assertCount(1, array_unique($results));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM social_identity'));
        self::assertCount(1, $this->events('registration.social'));
        self::assertCount(3, $this->events('authentication.login', 'success'));
    }

    /** Read actual shared redacted files, including events committed by concurrent workers.
     * @return list<array<string,string>>
     */
    private function events(?string $action = null, ?string $result = null): array
    {
        return $this->logs->read($this->accounts->clock->now(), limit: 1000, action: $action, result: $result)['items'];
    }

    public function testConcurrentDistinctIdentitiesWithSameVerifiedContactCannotMergeOrLeaveALosingAccount(): void
    {
        $now = $this->accounts->clock->now();
        $this->connection->close();
        $logger = $this->logs;
        $results = ParallelWorkers::run(
            array_map(static fn(string $subject): Closure => static function () use ($subject, $now, $logger): string {
                $connection = SyntheticDatabase::connect(operationLogger: $logger);
                try {
                    $identity = new ProviderIdentity(
                        'stable-google',
                        $subject,
                        new ProviderEmailEvidence('same-verified@example.invalid', true, 'google_id_token'),
                    );

                    return (string) InjectedServices::make(
                        SocialSignupWorkflow::class,
                        [$connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
                    )->create($identity, $now)->id;
                } catch (DomainException $failure) {
                    return $failure->getMessage();
                } finally {
                    $connection->close();
                }
            }, ['first-concurrent-subject', 'second-concurrent-subject']),
        );
        self::assertCount(
            1,
            array_filter($results, static fn(string $result): bool => 'authentication.link_required' === $result),
        );
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM social_identity'));
        self::assertCount(1, $this->events('registration.social'));
    }

    #[DataProvider('priorReservationCounts')]
    public function testSocialIdentityStaysBoundToTheNewAccountWhenOwnershipKeysHaveAdvancedIndependently(int $pending,
    ): void {
        for ($index = 0; $index < $pending; ++$index) {
            $this->accounts->registration->request(
                new RegistrationInput(
                    'EarlierPending' . $index,
                    'earlier.pending' . $index . '@example.invalid',
                    TestAccounts::PASSWORD,
                ),
                $this->accounts->address,
            );
        }
        $owner = $this->accounts->active('ExistingPublisher', 'existing.publisher@example.invalid');
        $this->accounts->grant($owner, $this->accounts->role(['publisher.create']));
        $api = (new CoreServices($this->connection, $this->accounts->clock))->resources();
        $managed = $api->accounts->createManaged($owner, 'Existing shared identity');
        $api->entries->create(
            $owner,
            new PublicationDraft(
                $managed->id,
                'calendify.event',
                'en',
                'Existing event',
                'existing-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-16'),
            ),
        );
        $identity = new ProviderIdentity('stable-github', 'new-after-authored-resources');
        $actor = $this->workflow()->create($identity, $this->accounts->clock->now());
        $row = $this->row($actor->id->bytes());
        self::assertSame(
            (string) $row['id'],
            (string) $this->connection->fetchOne(
                'SELECT account_id FROM social_identity WHERE provider_key=? AND subject=?',
                [$identity->provider, $identity->subject()],
            ),
        );
        self::assertTrue(
            InjectedServices::make(OwnershipQueries::class, [$this->connection])->publisherOwner(
                (string) $row['id'],
                (string) $row['id'],
            ),
        );
        self::assertEquals($actor->id, $this->workflow()->create($identity, $this->accounts->clock->now())->id);
        self::assertEquals($actor->id, $api->accounts->current($actor)->id);
        self::assertSame(
            '',
            $api->accounts->settings($actor)->displayName,
            'The login name does not populate the initially empty public display name.',
        );
    }

    private function workflow(?SocialSignupConfiguration $configuration = null): SocialSignupWorkflow
    {
        return InjectedServices::make(
            SocialSignupWorkflow::class,
            [$this->connection, $configuration ?? new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
        );
    }

    /** @return array<string, mixed> */
    private function row(string $uuid): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM account WHERE public_uuid=?',
            [$uuid],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);

        return $row;
    }

    public function testDefaultDeferredContactCreatesActivePasswordlessIdentityWithoutConfirmationOrPrivateHandle(
    ): void {
        $identity = new ProviderIdentity('stable-github', 'private-external-subject');
        $actor = $this->workflow()->create($identity, $this->accounts->clock->now());
        $row = $this->row($actor->id->bytes());
        self::assertSame('active', $row['state']);
        self::assertSame('user', $row['kind']);
        self::assertNotNull($row['activated_at']);
        self::assertNull($row['pending_until']);
        self::assertNull($row['password_hash']);
        self::assertNull($row['email']);
        self::assertNull($row['email_key']);
        self::assertFalse((bool) $row['reservation_eligible']);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9]{1,64}\z/', (string) $row['username']);
        self::assertStringNotContainsString('private-external-subject', (string) $row['username']);
        self::assertSame('1', $actor->securityVersion);
        self::assertSame(
            '0',
            (string) $this->connection->fetchOne('SELECT COUNT(*) FROM account_action WHERE account_id=?', [$row['id']]),
        );
        self::assertSame(['provider_key' => 'stable-github', 'subject' => 'private-external-subject'],
            $this->connection->fetchAssociative(
                'SELECT provider_key,subject FROM social_identity WHERE account_id=?',
                [$row['id']],
            ));
        $audit = json_encode($this->events(), \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('registration.social', $audit);
        self::assertStringNotContainsString('private-external-subject', $audit);
    }

    public function testOnlyPositivelyVerifiedContactIsRetainedAndCanonicalized(): void
    {
        $verified = new ProviderIdentity(
            'stable-google',
            'new-verified',
            new ProviderEmailEvidence('Reader@BÜCHER.example', true, 'google_id_token'),
        );
        $first = $this->workflow()->create($verified, $this->accounts->clock->now());
        $row = $this->row($first->id->bytes());
        self::assertSame('Reader@BÜCHER.example', $row['email']);
        self::assertSame('reader@xn--bcher-kva.example', $row['email_key']);
        foreach ([false, null] as $index => $flag) {
            $identity = new ProviderIdentity(
                'stable-github',
                'unverified-' . $index,
                new ProviderEmailEvidence('never-store@example.invalid', $flag, 'github_email_api'),
            );
            $actor = $this->workflow()->create($identity, $this->accounts->clock->now());
            self::assertNull($this->row($actor->id->bytes())['email']);
            self::assertNull($this->row($actor->id->bytes())['email_key']);
        }
    }

    public function testStrictContactPolicyAndExplicitProviderOverrideAreEnforcedBeforeCreation(): void
    {
        $identity = new ProviderIdentity('stable-github', 'missing-contact');
        $before = (string) $this->connection->fetchOne('SELECT COUNT(*) FROM account');
        $this->denied(fn() => $this
            ->workflow(new SocialSignupConfiguration(true, SocialEmailPolicy::RequireVerified))->create(
                $identity,
                $this->accounts->clock->now(),
            ), 'authentication.verified_contact_required');
        self::assertSame($before, (string) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        $configuration = new SocialSignupConfiguration(
            true,
            SocialEmailPolicy::RequireVerified,
            ['stable-github' => SocialEmailPolicy::Defer],
        );
        $actor = $this->workflow($configuration)->create($identity, $this->accounts->clock->now());
        self::assertNull($this->row($actor->id->bytes())['email']);
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected the Core policy refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testExistingStableIdentityWinsWithoutChangingDetailsAndCurrentBlockingStillApplies(): void
    {
        $identity = new ProviderIdentity('stable-github', 'same-subject');
        $first = $this->workflow()->create($identity, $this->accounts->clock->now());
        $before = $this->row($first->id->bytes());
        $differentEmail = new ProviderIdentity(
            'stable-github',
            'same-subject',
            new ProviderEmailEvidence('changed@example.invalid', true, 'github_email_api'),
        );
        $second = $this
            ->workflow(new SocialSignupConfiguration(true, SocialEmailPolicy::RequireVerified))->create(
                $differentEmail,
                $this->accounts->clock->now(),
            );
        self::assertSame((string) $first->id, (string) $second->id);
        self::assertSame($before, $this->row($first->id->bytes()));
        self::assertSame('1', (string) $this->connection->fetchOne('SELECT COUNT(*) FROM social_identity'));
        $this->connection->update('account', ['state' => 'blocked'], ['id' => $before['id']]);
        $this->denied(fn() => $this
            ->workflow()->create($identity, $this->accounts->clock->now()), 'authentication.blocked');
    }

    public function testMatchingVerifiedEmailCannotAttachToOrReplaceAnExistingAccount(): void
    {
        $existing = $this->accounts->active('ExistingOwner', 'existing@example.invalid');
        $before = $this->row($existing->id->bytes());
        $identity = new ProviderIdentity(
            'stable-google',
            'foreign-subject',
            new ProviderEmailEvidence('Existing@example.invalid', true, 'google_id_token'),
        );
        $this->denied(fn() => $this
            ->workflow()->create($identity, $this->accounts->clock->now()), 'authentication.link_required');
        self::assertSame($before, $this->row($existing->id->bytes()));
        self::assertSame('0', (string) $this->connection->fetchOne('SELECT COUNT(*) FROM social_identity'));
    }

    public function testDefaultRoleFailureRollsBackAccountAndLinkTogetherAndDisabledSignupIsClosed(): void
    {
        $identity = new ProviderIdentity('stable-github', 'rollback-subject');
        $before = (string) $this->connection->fetchOne('SELECT COUNT(*) FROM account');
        $this->denied(fn() => $this
            ->workflow(new SocialSignupConfiguration())->create($identity, $this->accounts->clock->now()),
            'registration.disabled');
        $rules = FixturePolicies::roles($this->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->selectDefaults(['calendify.provider']);
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_social_default_failure BEFORE INSERT ON role_assignment FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic default grant failure'",
        );
        try {
            $this->workflow()->create($identity, $this->accounts->clock->now());
            self::fail('A failed default grant must roll back the new account and link.');
        } catch (Exception) {
            self::assertSame([], $this->events('registration.social'));
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_social_default_failure');
        }
        self::assertSame($before, (string) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame('0', (string) $this->connection->fetchOne('SELECT COUNT(*) FROM social_identity'));
    }

    public function testGeneratedHandleRespectsConfiguredBlockedFragmentsWithoutUsingPrivateIdentity(): void
    {
        $workflow = InjectedServices::make(
            SocialSignupWorkflow::class,
            [
                $this->connection,
                new SocialSignupConfiguration(true),
                new RegistrationIdentityPolicy(blockedUsernameFragments: ['user']),
            ],
        );
        $actor = $workflow->create(
            new ProviderIdentity('stable-github', 'another-private-subject'),
            $this->accounts->clock->now(),
        );
        self::assertStringNotContainsString('user', strtolower((string) $this->row($actor->id->bytes())['username']));
    }

    public function testDeferringContactCannotBypassExplicitDomainRestrictions(): void
    {
        $workflow = InjectedServices::make(
            SocialSignupWorkflow::class,
            [
                $this->connection,
                new SocialSignupConfiguration(true),
                new RegistrationIdentityPolicy(allowedEmailHosts: ['allowed.example']),
            ],
        );
        $identity = new ProviderIdentity('stable-google', 'missing-domain-evidence');
        $this->denied(fn() => $workflow->create($identity, $this->accounts->clock->now()),
            'authentication.verified_contact_required');
        self::assertSame('0', (string) $this->connection->fetchOne('SELECT COUNT(*) FROM social_identity'));
    }

    public function testConfiguredDefaultRolesAreAssignedOnlyThroughCorePolicy(): void
    {
        $role = $this->connection->fetchOne("SELECT id FROM role WHERE role_key='calendify.provider'");
        self::assertNotFalse($role);
        $rules = FixturePolicies::roles($this->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->selectDefaults(['calendify.provider']);
        $actor = $this
            ->workflow()->create(
                new ProviderIdentity('stable-github', 'default-role-subject'),
                $this->accounts->clock->now(),
            );
        $row = $this->row($actor->id->bytes());
        self::assertSame(
            '1',
            (string) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM role_assignment WHERE account_id=? AND role_id=? AND scope_key='global'",
                [$row['id'], $role],
            ),
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logDirectory = sys_get_temp_dir() . '/calendify-social-signup-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
        $this->logs = new JsonFileLogger($this->logDirectory);
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
        if (isset($this->logDirectory)) {
            foreach (glob($this->logDirectory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->logDirectory);
        }
    }
}
