<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\ProviderRoleRequestsInterface;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ProviderRequestsTest extends TestCase
{
    private PublicationScenario $scenario;
    private RecordingOperationLogger $logs;
    private CoreFactory $factory;
    private ProviderRoleRequestsInterface $requests;

    public function testRequestIsPrivateIdempotentAndDoesNotGrantAuthority(): void
    {
        $accounts = $this->scenario->accounts;
        $alice = $accounts->active('Alice', 'alice@example.invalid');
        $bob = $accounts->active('Bob', 'bob@example.invalid');
        $request = $this->requests->request($alice, 'Invented public programme');
        self::assertSame('pending', $request->state);
        self::assertEquals($request, $this->requests->request($alice, 'A repeated request cannot replace the reason'));
        self::assertCount(1, $this->requests->mine($alice)->items);
        self::assertSame([], $this->requests->mine($bob)->items);
        self::assertCount(1, $this->logs->matching('provider.request'));
        try {
            $this->factory->resources()->accounts->createManaged($alice, 'Not yet allowed');
            self::fail('Pending application granted publisher creation.');
        } catch (AuthorizationDenied $failure) {
            self::assertSame('publisher.create', $failure->action);
        }
        try {
            $this->requests->pending($alice);
            self::fail('Applicant read the administrator queue.');
        } catch (AuthorizationDenied $failure) {
            self::assertSame('roles.manage', $failure->action);
        }
    }

    public function testApprovalUsesCurrentRoleGrantAndRevokesPriorAuthority(): void
    {
        $accounts = $this->scenario->accounts;
        $alice = $accounts->active('Alice', 'alice@example.invalid');
        $request = $this->requests->request($alice, 'Invented calendar');
        self::assertSame(
            (string) $request->id,
            (string) $this->requests->pending($this->scenario->admin)->items[0]->id,
        );
        $approved = $this->requests->review(
            $this->scenario->admin,
            $request->id,
            true,
            $accounts->roleVersion($this->scenario->role('calendify.provider')),
        );
        self::assertSame('approved', $approved->state);
        self::assertNotNull($approved->reviewedAt);
        self::assertSame([], $this->requests->pending($this->scenario->admin)->items);
        try {
            $this->factory->resources()->accounts->current($alice);
            self::fail('Old authority survived provider approval.');
        } catch (AuthenticationDenied $failure) {
            self::assertSame('authentication.no_longer_valid', $failure->getMessage());
        }
        $fresh = $accounts->login->password('Alice', TestAccounts::PASSWORD, $accounts->address);
        $publisher = $this->factory->resources()->accounts->createManaged($fresh, 'Approved invented publisher');
        $view = $this->factory->resources()->accounts->profile($fresh, $publisher->id);
        self::assertNotNull($view);
        self::assertSame('Approved invented publisher', $view->displayName);
        self::assertCount(1, $this->logs->matching('provider.review', 'approved'));
        $this->expectExceptionMessage('provider.request_conflict');
        $this->requests->review($this->scenario->admin, $request->id, false, '1');
    }

    public function testStaleRoleVersionRollsBackApprovalAndItsAudit(): void
    {
        $accounts = $this->scenario->accounts;
        $alice = $accounts->active('Alice', 'alice@example.invalid');
        $request = $this->requests->request($alice, 'Invented calendar');
        try {
            $this->requests->review($this->scenario->admin, $request->id, true, '2');
            self::fail('Stale role definition was approved.');
        } catch (DomainException $failure) {
            self::assertSame('roles.definition_conflict', $failure->getMessage());
        }
        self::assertSame('pending', $this->requests->mine($alice)->items[0]->state);
        self::assertSame([], $this->logs->matching('provider.review'));
        self::assertSame(
            $alice->securityVersion,
            $this->factory->resources()->accounts->current($alice)->securityVersion,
        );
    }

    public function testRejectWithdrawAndDailyLimitAreDistinctStateTransitions(): void
    {
        $accounts = $this->scenario->accounts;
        $alice = $accounts->active('Alice', 'alice@example.invalid');
        $requests = $this->factory->providerRoleRequests(dailyMaximum: 2);
        $first = $requests->request($alice, 'First');
        self::assertSame('rejected', $requests->review($this->scenario->admin, $first->id, false, '')->state);
        $second = $requests->request($alice, 'Second');
        self::assertSame('withdrawn', $requests->withdraw($alice, $second->id)->state);
        self::assertSame(2, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM provider_request'));
        try {
            $requests->request($alice, 'Over limit');
            self::fail('Application rate bound was ignored.');
        } catch (DomainException $failure) {
            self::assertSame('provider.request_limit', $failure->getMessage());
        }
        self::assertSame(
            $alice->securityVersion,
            $this->factory->resources()->accounts->current($alice)->securityVersion,
        );
        $this->expectExceptionMessage('provider.request_conflict');
        $requests->withdraw($alice, $second->id);
    }

    public function testAnotherOwnerCannotWithdrawAndCannotInspectReasons(): void
    {
        $accounts = $this->scenario->accounts;
        $alice = $accounts->active('Alice', 'alice@example.invalid');
        $bob = $accounts->active('Bob', 'bob@example.invalid');
        $request = $this->requests->request($alice, 'Private invented reason');
        try {
            $this->requests->withdraw($bob, $request->id);
            self::fail('Another account withdrew the application.');
        } catch (DomainException $failure) {
            self::assertSame('provider.request_conflict', $failure->getMessage());
        }
        self::assertSame('pending', $this->requests->mine($alice)->items[0]->state);
        self::assertSame([], $this->requests->mine($bob)->items);
    }

    public function testFeatureSwitchDoesNotPreventWithdrawalOrReview(): void
    {
        $accounts = $this->scenario->accounts;
        $alice = $accounts->active('Alice', 'alice@example.invalid');
        $request = $this->requests->request($alice, 'Private invented reason');
        $disabled = $this->factory->providerRoleRequests(acceptRequests: false);
        self::assertSame('withdrawn', $disabled->withdraw($alice, $request->id)->state);
        $this->expectExceptionMessage('provider.requests_disabled');
        $disabled->request($alice, 'New reason');
    }

    public function testPendingQueueHasStableKeysetPages(): void
    {
        $accounts = $this->scenario->accounts;
        foreach (['Alice', 'Bob', 'Carol'] as $name) {
            $this->requests->request(
                $accounts->active($name, strtolower($name) . '@example.invalid'),
                'Invented ' . $name,
            );
        }
        $page1 = $this->requests->pending($this->scenario->admin, limit: 2);
        self::assertCount(2, $page1->items);
        self::assertNotNull($page1->next);
        $page2 = $this->requests->pending($this->scenario->admin, $page1->next, 2);
        self::assertCount(1, $page2->items);
        self::assertNull($page2->next);
        self::assertNotContains(
            (string) $page2->items[0]->id,
            array_map(static fn($item): string => (string) $item->id, $page1->items),
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->scenario = new PublicationScenario($this->logs);
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->requests = $this->factory->providerRoleRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
