<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\AccountErasureInterface;
use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;

final class AccountErasureTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $core;
    private ErasureLog $log;
    private string $directory;
    private AuthenticatedAccount $alice;

    public function testConfirmationCommitsPrivateSqlBeforeExternalLoggingAndReturnsNoReceipt(): void
    {
        $result = $this->confirm($this->api());
        self::assertFalse($this->state());
        self::assertFalse($result->cleanupPending);
        self::assertTrue($result->logRecorded);
        self::assertSame([(string) $this->alice->id],
            array_keys($this->log->accounts($this->scenario->accounts->clock->now())));
        $this->failure(fn() => $this->core->resources()->accounts->current($this->alice),
            'authentication.no_longer_valid');
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertSame(
            $this->scenario->owner->id,
            $this->core->resources()->accounts->current($this->scenario->owner)->id,
        );
    }

    private function confirm(AccountErasureInterface $api): AccountErasureResult
    {
        return $api->confirm($this->alice, TestAccounts::PASSWORD, $this->scenario->accounts->address);
    }

    /** @param list<AccountStateCleanup> $cleanup */
    private function api(array $cleanup = []): AccountErasure
    {
        $security = new SecurityFactory(
            $this->scenario->connection, $this->scenario->accounts->clock,
            $this->scenario->accounts->securityDirectory, str_repeat('synthetic-only-key', 3),
        );

        return $security->accountErasure($this->scenario->accounts->hasher, $this->log, $cleanup);
    }

    private function state(): mixed
    {
        return $this->scenario->connection->fetchOne(
            'SELECT state FROM account WHERE public_uuid=?',
            [$this->alice->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function failure(callable $operation, string $expected): void
    {
        try {
            $operation();
            self::fail('Expected fixed failure ' . $expected);
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($expected, $failure->getMessage());
        }
    }

    public function testSocialOnlyProofUsesSingleConfirmationAndRemovesPrivatePayload(): void
    {
        $api = $this->api();
        $actor = InjectedServices::make(
            SocialSignupWorkflow::class,
            [$this->scenario->connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
        )
            ->create(
                new ProviderIdentity('stable-github', 'erasure-social-subject'),
                $this->scenario->accounts->clock->now(),
            );
        $owner = $this->scenario->accounts->internal($actor);
        $link = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne(
                'SELECT public_uuid FROM social_identity WHERE account_id=?',
                [$owner],
            ),
        );
        $proof = ProviderReauthenticationToken::issue();
        $binding = new ProviderProofBinding(
            SensitiveAccountAction::Erasure, 'stable-github', $link,
            hash('sha256', "stable-github\0erasure-social-subject"), null, '1', true,
        );
        (new ProviderProofQueries($this->scenario->connection))->insert(
            $owner,
            '1',
            $proof,
            $this->scenario->accounts->clock->now()->modify('+5 minutes')->format('Y-m-d H:i:s.u'),
            ProviderProofPayload::encode($binding),
        );
        $receipt = $api->confirm($actor, '', $this->scenario->accounts->address, providerProof: $proof);
        self::assertFalse($this->scenario->connection->fetchOne('SELECT id FROM account WHERE id=?', [$owner]));
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM account_action WHERE account_id=?',
                [$owner],
            ),
        );
        self::assertArrayHasKey((string) $actor->id, $this->log->accounts($this->scenario->accounts->clock->now()));
        self::assertFalse($receipt->cleanupPending);
        self::assertSame(
            $this->scenario->owner->id,
            $this->core->resources()->accounts->current($this->scenario->owner)->id,
        );
    }

    public function testWrongPasswordDoesNotDisableOrPublishAJob(): void
    {
        $api = $this->api();
        $this->failure(
            fn() => $api->confirm($this->alice, 'Invented wrong password', $this->scenario->accounts->address),
            'account.reauthentication_failed',
        );
        self::assertSame('active', $this->state());
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertSame(0, count($this->log->accounts($this->scenario->accounts->clock->now())));
    }

    public function testSingleConfirmationUsesCurrentAccountStateWithoutAStoredPreview(): void
    {
        $api = $this->api();
        $accounts = InjectedServices::make(
            Accounts::class,
            [$this->scenario->connection, $this->scenario->accounts->clock],
        );
        $settings = $accounts->settings($this->alice);
        $accounts->update(
            $this->alice,
            $this->alice->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('Changed own profile')->withProfileVisibility(
                $settings->profileVisibility,
            )->withPreferences($settings->preferences)->withoutBiography()->withoutWebsite(),
        );
        $receipt = $api->confirm($this->alice, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($this->state());
        self::assertFalse($receipt->cleanupPending);
    }

    public function testFinalAdministratorRefusesBeforePartialIntent(): void
    {
        $api = $this->api();
        $this->failure(
            fn() => $api->confirm($this->scenario->admin, TestAccounts::PASSWORD, $this->scenario->accounts->address),
            'roles.last_administrator',
        );
        self::assertSame(
            $this->scenario->admin->id,
            $this->core->resources()->accounts->current($this->scenario->admin)->id,
        );
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertSame(0, count($this->log->accounts($this->scenario->accounts->clock->now())));
    }

    public function testSolePublisherIsAutomaticallyDeletedWithTheConfirmedAccount(): void
    {
        $api = $this->api();
        $receipt = $api->confirm($this->scenario->owner, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse(
            $this->scenario->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$this->scenario->publisher->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertFalse(
            $this->scenario->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$this->scenario->owner->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertFalse($receipt->cleanupPending);
        self::assertSame(
            $this->scenario->admin->id,
            $this->core->resources()->accounts->current($this->scenario->admin)->id,
        );
    }

    public function testGenuineSharedPublisherSurvivesAndErasingOwnerCannotRemainItsLastOwner(): void
    {
        $api = $this->api();
        $target = new OwnershipTarget('publisher', $this->scenario->publisher);
        $ownership = $this->core->ownership();
        $before = $ownership->state($this->scenario->owner, $target);
        $offer = $ownership->propose(
            $this->scenario->owner,
            $target,
            $before->version,
            $before->resourceVersion,
            $this->alice->id,
            role: new OwnershipRole(
                $this->scenario->role('calendify.publisher_owner'),
                $this->scenario->accounts->roleVersion($this->scenario->role('calendify.publisher_owner')),
            ),
        );
        $ownership->accept($this->alice, $offer->id, $offer->version);
        $this->alice = $this->scenario->accounts->login->password(
            'Alice',
            TestAccounts::PASSWORD,
            $this->scenario->accounts->address,
        );
        $receipt = $api->confirm($this->alice, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertEquals([$this->scenario->owner->id], $ownership->state($this->scenario->owner, $target)->owners);
        self::assertFalse($receipt->cleanupPending);
        self::assertEquals([$this->scenario->owner->id], $ownership->state($this->scenario->owner, $target)->owners);
        self::assertNotNull(
            $this->core->resources()->accounts->profile($this->scenario->owner, $this->scenario->publisher),
        );
    }

    public function testHostPendingCleanupSurvivesAccountRemovalAndResumesWithoutRelogin(): void
    {
        $calls = 0;
        $participant = $this->createStub(AccountStateCleanup::class);
        $participant->method('key')->willReturn('synthetic.private_state.1');
        $participant->method('erase')->willReturnCallback(function (Identity $account, int $limit) use (&$calls): bool {
            self::assertEquals($this->alice->id, $account);
            self::assertSame(100, $limit);

            return ++$calls > 1;
        });
        $api = $this->api([$participant]);
        $result = $this->confirm($api);
        self::assertTrue($result->cleanupPending);
        self::assertFalse($this->state());
        self::assertSame(1, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertTrue($api->cleanup($this->alice->id));
        self::assertSame(2, $calls);
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
    }

    public function testPublisherOwnerPreservesAChildWhenItsOnlyDirectOwnerErases(): void
    {
        $api = $this->api();
        $event = $this->scenario->event(visibility: 'private');
        $target = new OwnershipTarget('publication', $event->id);
        $ownership = $this->core->ownership();
        $before = $ownership->state($this->scenario->owner, $target);
        $offer = $ownership->propose(
            $this->scenario->owner,
            $target,
            $before->version,
            $before->resourceVersion,
            $this->alice->id,
            role: new OwnershipRole(
                $this->scenario->role('calendify.publisher_owner'),
                $this->scenario->accounts->roleVersion($this->scenario->role('calendify.publisher_owner')),
            ),
        );
        $ownership->accept($this->alice, $offer->id, $offer->version);
        $this->alice = $this->scenario->accounts->login->password(
            'Alice',
            TestAccounts::PASSWORD,
            $this->scenario->accounts->address,
        );
        self::assertEquals([$this->alice->id], $ownership->state($this->alice, $target)->owners);
        $receipt = $api->confirm($this->alice, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertSame([], $ownership->state($this->scenario->owner, $target)->owners);
        self::assertNotNull($this->core->resources()->find($this->scenario->owner, $event->id));
        self::assertNotNull(
            $this->core->resources()->accounts->profile($this->scenario->owner, $this->scenario->publisher),
        );
    }

    public function testSharedRunKeepsAnotherParticipantAndLastAccountErasureRemovesOnlyItsOrphan(): void
    {
        $api = $this->api();
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $charlie = $this->scenario->accounts->active('Charlie', 'charlie@example.invalid');
        $calendar = $this->scenario->calendar();
        $run = $this->syntheticRun($calendar->id, $this->alice, [[$this->alice, 'active'], [$bob, 'ended']]);
        $independent = $this->syntheticRun($calendar->id, $charlie, [[$charlie, 'active']]);
        $connection = $this->scenario->connection;
        foreach ([$run, $independent] as $unit) {
            $connection->insert('cache_evaluation_coverage', [
                'unit_kind' => 'run',
                'unit_id' => $unit,
                'generation_token' => random_bytes(16),
                'date_from' => '2026-11-01',
                'date_until' => '2026-11-02',
                'utc_from' => '2026-11-01 00:00:00',
                'utc_until' => '2026-11-02 00:00:00',
                'fingerprint' => str_repeat('f', 32),
                'expected_row_count' => 0,
                'completed_at' => '2026-11-01 00:00:00',
            ], ['generation_token' => ParameterType::BINARY, 'fingerprint' => ParameterType::BINARY]);
        }
        $before = $connection->fetchAssociative(
            'SELECT account_id,state,role_key,notifications FROM collection_subscription WHERE run_id=? AND account_id=?',
            [$run, $this->scenario->accounts->internal($bob)],
        );
        $receipt = $api->confirm($this->alice, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertSame(['anchor_date' => '2026-11-01', 'timezone' => 'UTC', 'created_by' => null],
            $connection->fetchAssociative(
                'SELECT anchor_date,timezone,created_by FROM collection_run WHERE id=?',
                [$run],
            ));
        self::assertSame(
            $before,
            $connection->fetchAssociative(
                'SELECT account_id,state,role_key,notifications FROM collection_subscription WHERE run_id=?',
                [$run],
            ),
        );
        self::assertSame(
            1,
            (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM cache_evaluation_coverage WHERE unit_kind='run' AND unit_id=?",
                [$run],
            ),
        );
        $receipt = $api->confirm($bob, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertFalse($connection->fetchOne('SELECT id FROM collection_run WHERE id=?', [$run]));
        self::assertSame(
            $independent,
            (string) $connection->fetchOne('SELECT id FROM collection_run WHERE id=?', [$independent]),
        );
        self::assertSame(
            0,
            (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM cache_evaluation_coverage WHERE unit_kind='run' AND unit_id=?",
                [$run],
            ),
        );
        self::assertSame(
            1,
            (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM cache_evaluation_coverage WHERE unit_kind='run' AND unit_id=?",
                [$independent],
            ),
        );
        self::assertSame(2, count($this->log->accounts($this->scenario->accounts->clock->now())));
    }

    /** Fixed invented footprint, not a claim of production programme authoring.
     * @param list<array{AuthenticatedAccount,string}> $participants
     */
    private function syntheticRun(Identity $collection, AuthenticatedAccount $owner, array $participants): string
    {
        $connection = $this->scenario->connection;
        $connection->insert('collection_run', [
            'public_uuid' => Identity::create()->bytes(),
            'collection_id' => $this->scenario->internal($collection),
            'created_by' => $this->scenario->accounts->internal($owner),
            'anchor_date' => '2026-11-01',
            'timezone' => 'UTC',
            'created_at' => '2026-11-01 00:00:00',
        ], ['public_uuid' => ParameterType::BINARY]);
        $run = (string) $connection->lastInsertId();
        $connection->insert('ownership_scope', ['collection_run_id' => $run, 'resolved' => 1]);
        $connection->insert(
            'ownership_member',
            [
                'scope_id' => (string) $connection->lastInsertId(),
                'account_id' => $this->scenario->accounts->internal($owner),
            ],
        );
        foreach ($participants as [$actor, $state]) {
            $connection->insert(
                'collection_subscription',
                [
                    'account_id' => $this->scenario->accounts->internal($actor),
                    'run_id' => $run,
                    'state' => $state,
                    'role_key' => 'participant',
                    'notifications' => 1,
                ],
            );
        }

        return $run;
    }

    public function testAnotherPersonsExactMarkPreservesRunAndDoesNotSignalPrivateMarkChoices(): void
    {
        $api = $this->api();
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $calendar = $this->scenario->calendar();
        $event = $this->scenario->event();
        $placement = $this->core->resources()->collections->attach(
            $this->scenario->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $calendar->version,
        );
        $run = $this->syntheticRun($calendar->id, $this->alice, []);
        $connection = $this->scenario->connection;
        $row = $connection->fetchAssociative(
            'SELECT id,public_uuid FROM time_rule WHERE content_id=?',
            [$this->scenario->internal($event->id)],
        );
        self::assertIsArray($row);
        $runUuid = Identity::fromBytes(
            (string) $connection->fetchOne('SELECT public_uuid FROM collection_run WHERE id=?', [$run]),
        );
        $path = PlacementPath::fromString((string) $placement->id);
        $target = SelectionTarget::personal(
            $event->id,
            Identity::fromBytes((string) $row['public_uuid']),
            'unit',
            $runUuid,
            $path,
        );
        $connection->insert('personal_selection', [
            'account_id' => $this->scenario->accounts->internal($bob),
            'publication_id' => $this->scenario->internal($event->id),
            'series_id' => $row['id'],
            'original_key' => 'unit',
            'run_id' => $run,
            'placement_path' => (string) $path,
            'target_key' => $target->digest(),
            'kind' => 'agenda',
            'notifications' => 0,
            'created_at' => '2026-11-01 00:00:00',
        ], ['target_key' => ParameterType::BINARY]);
        $connection->executeStatement(
            "UPDATE personal_selection SET kind='ignore',notifications=1 WHERE run_id=?",
            [$run],
        );
        $receipt = $api->confirm($this->alice, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertSame($run, (string) $connection->fetchOne('SELECT id FROM collection_run WHERE id=?', [$run]));
        self::assertSame(
            1,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM personal_selection WHERE run_id=?', [$run]),
        );
    }

    public function testMissingConfirmedHostParticipantCannotClaimCleanupCompletion(): void
    {
        $participant = $this->createStub(AccountStateCleanup::class);
        $participant->method('key')->willReturn('synthetic.required_host.1');
        $participant->method('erase')->willReturn(false);
        $result = $this->confirm($this->api([$participant]));
        self::assertTrue($result->cleanupPending);
        $this->failure(fn() => $this->api()->cleanup($this->alice->id), 'erasure.cleanup_registration_changed');
        self::assertFalse($this->state());
        self::assertSame(1, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->core = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->alice = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $this->directory = sys_get_temp_dir() . '/calendify-confirmed-erasure-log-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (new FilesystemIterator($this->directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}
