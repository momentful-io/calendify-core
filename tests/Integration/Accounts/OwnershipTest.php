<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\OwnershipInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

final class OwnershipTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;
    private OwnershipInterface $ownership;

    public function testNewPublisherHasGenuineOwnerAndCreatingEditorDoesNotBecomePublicationOwner(): void
    {
        $owner = $this->scenario->owner;
        $publisher = $this->publisher();
        self::assertEquals([$owner->id], $this->ownership->state($owner, $publisher)->owners);
        $editor = $this->scenario->editor(
            'Editor',
            ['event.create', 'event.publish', 'event.manage', 'publication.read_private'],
        );
        $event = $this->scenario->publications->create(
            $editor,
            new PublicationDraft(
                $publisher->id,
                'calendify.event',
                'en',
                'An editor created this',
                'created-by-editor',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        $target = new OwnershipTarget('publication', $event->id);
        self::assertSame([], $this->ownership->state($owner, $target)->owners);
        foreach ([$editor, $this->scenario->admin] as $other) {
            $this->denied(fn() => $this->ownership->state($other, $target), 'resource.not_found');
        }
        self::assertNotNull($this->factory->resources()->find($editor, $event->id));
    }

    private function publisher(): OwnershipTarget
    {
        return new OwnershipTarget('publisher', $this->scenario->publisher);
    }

    private function denied(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('An unauthorized or stale ownership operation succeeded.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testRecipientConsentCreatesNarrowPublicationOwnershipAndGrantWithoutPublisherOwnership(): void
    {
        $owner = $this->scenario->owner;
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $first = $this->scenario->event('first', 'private');
        $second = $this->scenario->event('second', 'private');
        $target = new OwnershipTarget('publication', $first->id);
        $state = $this->ownership->state($owner, $target);
        $offer = $this->ownership->propose(
            $owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $this->ownerRole(),
        );
        self::assertSame([], $this->ownership->state($owner, $target)->owners);
        self::assertNull($this->factory->resources()->find($bob, $first->id));
        $accepted = $this->ownership->accept($bob, $offer->id, $offer->version);
        self::assertSame('accepted', $accepted->state);
        $this->denied(fn() => $this->ownership->offers($bob), 'authentication.no_longer_valid');
        $bob = $this->login('Bob');
        self::assertEquals([$bob->id], $this->ownership->state($bob, $target)->owners);
        self::assertNotNull($this->factory->resources()->find($bob, $first->id));
        self::assertNull($this->factory->resources()->find($bob, $second->id));
        $this->denied(
            fn() => $this->factory->resources()->accounts->update(
                $bob,
                $this->scenario->publisher,
                '1',
                AccountPatch::empty()->withDisplayName('Unauthorized name'),
            ),
            'resource.not_found',
        );
        $this->denied(fn() => $this->ownership->state($bob, $this->publisher()), 'resource.not_found');
        self::assertSame(
            $first->id->bytes(),
            $this->scenario->connection->fetchOne(
                'SELECT p.public_uuid FROM role_assignment r JOIN publication p ON p.id=r.publication_id WHERE r.account_id=?',
                [$this->scenario->accounts->internal($bob)],
            ),
        );
    }

    private function ownerRole(): OwnershipRole
    {
        return $this->roleChoice($this->scenario->role('calendify.publisher_owner'));
    }

    private function roleChoice(Identity $id): OwnershipRole
    {
        return new OwnershipRole($id, $this->scenario->accounts->roleVersion($id));
    }

    private function login(string $name): AuthenticatedAccount
    {
        return $this->scenario->accounts->login->password(
            $name,
            TestAccounts::PASSWORD,
            $this->scenario->accounts->address,
        );
    }

    public function testPublisherTransferRemovesItsOwnGrantAndKeepsAnIndependentEditorGrant(): void
    {
        $owner = $this->scenario->owner;
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $role = $this->scenario->accounts->role(['event.manage']);
        $roleUuid = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $independent = $this->factory
            ->roleAssignments()->assign(
                $this->scenario->admin,
                $owner->id,
                $roleUuid,
                $this->scenario->accounts->roleVersion($roleUuid),
                RoleScope::publisher($this->scenario->publisher),
            );
        $owner = $this->login('Owner');
        $state = $this->ownership->state($owner, $this->publisher());
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            'transfer',
            $this->ownerRole(),
        );
        $this->ownership->accept($bob, $offer->id, '1');
        $bob = $this->login('Bob');
        $owner = $this->login('Owner');
        self::assertEquals([$bob->id], $this->ownership->state($bob, $this->publisher())->owners);
        $this->denied(fn() => $this->ownership->state($owner, $this->publisher()), 'resource.not_found');
        self::assertSame(
            1,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE public_uuid=?',
                [$independent->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment a JOIN role r ON r.id=a.role_id WHERE a.account_id=? AND r.role_key=?',
                [$this->scenario->accounts->internal($owner), 'calendify.publisher_owner'],
            ),
        );
        $publisher = $this->factory->resources()->accounts->profile($bob, $this->scenario->publisher);
        self::assertNotNull($publisher);
        self::assertNotSame(
            $publisher->version,
            $this->factory->resources()->accounts->update(
                $bob,
                $publisher->id,
                $publisher->version,
                AccountPatch::empty()->withDisplayName('Consented ownership'),
            )->version,
        );
    }

    public function testUnrelatedAdministratorCannotReadOrAcceptPrivateOfferAndNoGrantPrecedesConsent(): void
    {
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $state = $this->ownership->state($this->scenario->owner, $this->publisher());
        $offer = $this->ownership->propose(
            $this->scenario->owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $this->ownerRole(),
        );
        foreach ([$this->scenario->owner, $this->scenario->admin] as $wrong) {
            $this->denied(fn() => $this->ownership->accept($wrong, $offer->id, '1'), 'resource.not_found');
        }
        $this->denied(fn() => $this->ownership->offer($this->scenario->admin, $offer->id), 'resource.not_found');
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE account_id=?',
                [$this->scenario->accounts->internal($bob)],
            ),
        );
        self::assertSame('pending', $this->ownership->offer($bob, $offer->id)->state);
    }

    public function testChangedResourceAndChangedOwnerSetRejectStaleConsentAtomically(): void
    {
        $owner = $this->scenario->owner;
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $cara = $this->scenario->accounts->active('Cara', 'cara@example.invalid');
        $state = $this->ownership->state($owner, $this->publisher());
        $stale = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
        );
        $this->factory->resources()->accounts->update(
            $owner,
            $this->scenario->publisher,
            $state->resourceVersion,
            AccountPatch::empty()->withDisplayName('Changed while offered'),
        );
        $this->denied(fn() => $this->ownership->accept($bob, $stale->id, '1'), 'write.precondition_failed');
        $state = $this->ownership->state($owner, $this->publisher());
        $first = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
        );
        $second = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $cara->id,
        );
        $this->ownership->accept($bob, $first->id, '1');
        $this->denied(fn() => $this->ownership->accept($cara, $second->id, '1'), 'write.precondition_failed');
        self::assertSame('pending', $this->ownership->offer($cara, $second->id)->state);
        self::assertEqualsCanonicalizing([$owner->id, $bob->id],
            $this->ownership->state($owner, $this->publisher())->owners);
    }

    public function testChangedRoleAndProposerSecurityFenceRejectConsentWithoutOwnershipOrGrants(): void
    {
        $owner = $this->scenario->owner;
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $role = $this->scenario->accounts->role(['event.manage']);
        $definition = $this->roleChoice(
            Identity::fromBytes(
                (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
            ),
        );
        $state = $this->ownership->state($owner, $this->publisher());
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $definition,
        );
        // Separate committed operator definition edit; no target owns this unassigned role yet.
        $key = (string) $this->scenario->connection->fetchOne('SELECT role_key FROM role WHERE id=?', [$role]);
        $rules = FixturePolicies::roles($this->scenario->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->define($key, ['event.link.edit']);
        self::assertFalse($this->ownership->offer($bob, $offer->id)->grantCurrent);
        self::assertNull($this->ownership->offer($bob, $offer->id)->grant);
        $this->denied(fn() => $this->ownership->accept($bob, $offer->id, '1'), 'roles.definition_conflict');
        $other = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
        );
        $account = $this->factory->accountAdministration()->account($this->scenario->admin, $owner->id);
        $this->factory
            ->accountAdministration()->state(
                $this->scenario->admin,
                $owner->id,
                $account->version,
                false,
                'Invented owner block',
            );
        $this->denied(fn() => $this->ownership->accept($bob, $other->id, '1'), 'ownership.proposer_changed');
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE account_id=?',
                [$this->scenario->accounts->internal($bob)],
            ),
        );
    }

    public function testWithdrawRejectExpiryAndStaleAcceptanceCannotAddOwners(): void
    {
        $owner = $this->scenario->owner;
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $state = $this->ownership->state($owner, $this->publisher());
        foreach (['withdrawn', 'rejected'] as $decision) {
            $offer = $this->ownership->propose(
                $owner,
                $this->publisher(),
                $state->version,
                $state->resourceVersion,
                $bob->id,
            );
            $result = $this->ownership->close('withdrawn' === $decision ? $owner : $bob, $offer->id, '1', $decision);
            self::assertSame($decision, $result->state);
            $this->denied(fn() => $this->ownership->accept($bob, $offer->id, '1'), 'write.precondition_failed');
        }
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
        );
        $this->denied(fn() => $this->ownership->accept($bob, $offer->id, '2'), 'write.precondition_failed');
        $this->scenario->accounts->clock->sleep(7 * 86400);
        $this->denied(fn() => $this->ownership->accept($bob, $offer->id, '1'), 'ownership.offer_expired');
        self::assertEquals([$owner->id], $this->ownership->state($owner, $this->publisher())->owners);
    }

    public function testAcceptanceReplayAfterReloginDoesNotRepeatGrantsOrFences(): void
    {
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $state = $this->ownership->state($this->scenario->owner, $this->publisher());
        $offer = $this->ownership->propose(
            $this->scenario->owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $this->ownerRole(),
        );
        $accepted = $this->ownership->accept($bob, $offer->id, '1');
        $bob = $this->login('Bob');
        self::assertEquals($accepted, $this->ownership->accept($bob, $offer->id, '1'));
        self::assertEquals($accepted, $this->ownership->accept($bob, $offer->id, '2'));
        self::assertSame($bob->securityVersion, $this->login('Bob')->securityVersion);
        self::assertSame(
            1,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE account_id=?',
                [$this->scenario->accounts->internal($bob)],
            ),
        );
        $this->denied(fn() => $this->ownership->accept($bob, $offer->id, '3'), 'write.precondition_failed');
    }

    public function testOwnershipDoesNotPermitDelegatingAnActionTheProposerDoesNotHold(): void
    {
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $role = $this->scenario->accounts->role(['moderation.inspect']);
        $definition = $this->roleChoice(
            Identity::fromBytes(
                (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
            ),
        );
        $state = $this->ownership->state($this->scenario->owner, $this->publisher());
        $this->denied(
            fn() => $this->ownership->propose(
                $this->scenario->owner,
                $this->publisher(),
                $state->version,
                $state->resourceVersion,
                $bob->id,
                role: $definition,
            ),
            'access.denied',
        );
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM ownership_offer'));
    }

    public function testPersonalOriginalTransferUsesConsentedCustodyAndHistoricalUploaderDoesNotKeepAccess(): void
    {
        $alice = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $directory = sys_get_temp_dir() . '/calendify-ownership-original-' . bin2hex(random_bytes(8));
        $media = $this->factory->media(new LocalOriginalStorage($directory));
        try {
            $bytes = SyntheticImages::png();
            $asset = $media->upload(
                $alice,
                Identity::create(),
                $bytes,
                new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented holder'),
            );
            $target = new OwnershipTarget('media', $asset->id);
            $state = $this->ownership->state($alice, $target);
            $offer = $this->ownership->propose(
                $alice,
                $target,
                $state->version,
                $state->resourceVersion,
                $bob->id,
                'transfer',
            );
            $this->ownership->accept($bob, $offer->id, '1');
            $alice = $this->login('Alice');
            $bob = $this->login('Bob');
            self::assertSame($bytes, $media->original($bob, $asset->id)->content());
            self::assertSame([], $media->assets($alice)->items);
            self::assertEquals([$asset], $media->assets($bob)->items);
            $this->denied(fn() => $media->original($alice, $asset->id), 'resource.not_found');
            $this->denied(fn() => $media->original($this->scenario->admin, $asset->id), 'resource.not_found');
            self::assertSame(
                $this->scenario->accounts->internal($alice),
                (string) $this->scenario->connection->fetchOne('SELECT uploaded_by FROM media_asset'),
            );
            self::assertEquals([$bob->id], $this->ownership->state($bob, $target)->owners);
        } finally {
            foreach (new FilesystemIterator($directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($directory);
        }
    }

    public function testOfferPagesArePrivateBoundedAndStableAcrossClosedOffers(): void
    {
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $state = $this->ownership->state($this->scenario->owner, $this->publisher());
        $ids = [];
        for ($number = 0; $number < 5; ++$number) {
            $offer = $this->ownership->propose(
                $this->scenario->owner,
                $this->publisher(),
                $state->version,
                $state->resourceVersion,
                $bob->id,
            );
            $ids[] = (string) $offer->id;
            if (0 === $number) {
                $this->ownership->close($bob, $offer->id, '1', 'rejected');
            }
        }
        $seen = [];
        $after = null;
        do {
            $page = $this->ownership->offers($bob, $after, 2);
            foreach ($page->items as $item) {
                $seen[] = (string) $item->id;
            }
            $after = $page->next;
        } while (null !== $after);
        self::assertSame($ids, $seen);
        self::assertSame([], $this->ownership->offers($this->scenario->admin)->items);
        $this->expectExceptionMessage('ownership.invalid_page');
        $this->ownership->offers($bob, limit: 51);
    }

    public function testExplicitIndependentReassignmentKeepsTheSameGrantAfterOwnershipTransfer(): void
    {
        $owner = $this->scenario->owner;
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $state = $this->ownership->state($owner, $this->publisher());
        $stale = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            'transfer',
        );
        $grant = $this->factory
            ->roleAssignments()->assign(
                $this->scenario->admin,
                $owner->id,
                $this->ownerRole()->id,
                $this->ownerRole()->version,
                RoleScope::publisher($this->scenario->publisher),
            );
        $this->denied(fn() => $this->ownership->accept($bob, $stale->id, '1'), 'write.precondition_failed');
        $state = $this->ownership->state($owner, $this->publisher());
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            'transfer',
            $this->ownerRole(),
        );
        $this->ownership->accept($bob, $offer->id, '1');
        $owner = $this->login('Owner');
        self::assertSame(
            1,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE public_uuid=?',
                [$grant->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertNotNull($this->factory->resources()->accounts->profile($owner, $this->scenario->publisher));
        $this->denied(fn() => $this->ownership->state($owner, $this->publisher()), 'resource.not_found');
    }

    public function testLastOwnerCannotLeaveAndCoownerLeavingPreservesResourceAndIndependentGrants(): void
    {
        $owner = $this->scenario->owner;
        $state = $this->ownership->state($owner, $this->publisher());
        $this->denied(
            fn() => $this->ownership->leave($owner, $this->publisher(), $state->version, $state->resourceVersion),
            'ownership.last_owner_requires_plan',
        );
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $this->ownerRole(),
        );
        $this->ownership->accept($bob, $offer->id, '1');
        $bob = $this->login('Bob');
        $state = $this->ownership->state($bob, $this->publisher());
        $this->denied(fn() => $this->ownership->leave($bob, $this->publisher(), '1', $state->resourceVersion),
            'write.precondition_failed');
        $remaining = $this->ownership->leave($bob, $this->publisher(), $state->version, $state->resourceVersion);
        self::assertEquals([$owner->id], $remaining->owners);
        $bob = $this->login('Bob');
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE account_id=?',
                [$this->scenario->accounts->internal($bob)],
            ),
        );
        self::assertNotNull($this->factory->resources()->accounts->profile($owner, $this->scenario->publisher));
        $this->denied(fn() => $this->ownership->state($bob, $this->publisher()), 'resource.not_found');
    }

    public function testTransferToExistingCoownerTracksMultipleConsentedGrantsAndLeavingRevokesOnlyThose(): void
    {
        $owner = $this->scenario->owner;
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $cara = $this->scenario->accounts->active('Cara', 'cara@example.invalid');
        $narrowRole = $this->scenario->accounts->role(['event.manage']);
        $narrow = $this->roleChoice(
            Identity::fromBytes(
                (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$narrowRole]),
            ),
        );
        $state = $this->ownership->state($owner, $this->publisher());
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $narrow,
        );
        $this->ownership->accept($bob, $offer->id, '1');
        $state = $this->ownership->state($owner, $this->publisher());
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $cara->id,
        );
        $this->ownership->accept($cara, $offer->id, '1');
        $state = $this->ownership->state($owner, $this->publisher());
        $offer = $this->ownership->propose(
            $owner,
            $this->publisher(),
            $state->version,
            $state->resourceVersion,
            $bob->id,
            'transfer',
            $this->ownerRole(),
        );
        $bob = $this->login('Bob');
        $this->ownership->accept($bob, $offer->id, '1');
        $bob = $this->login('Bob');
        self::assertSame(
            2,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM ownership_grant WHERE account_id=?',
                [$this->scenario->accounts->internal($bob)],
            ),
        );
        $state = $this->ownership->state($bob, $this->publisher());
        $this->ownership->leave($bob, $this->publisher(), $state->version, $state->resourceVersion);
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne(
                'SELECT COUNT(*) FROM role_assignment WHERE account_id=?',
                [$this->scenario->accounts->internal($bob)],
            ),
        );
        $cara = $this->login('Cara');
        self::assertEquals([$cara->id], $this->ownership->state($cara, $this->publisher())->owners);
    }

    public function testMachineCredentialsCannotAcquireOrProposeOwnershipEvenWithPublisherManagement(): void
    {
        $service = $this->factory->serviceAccounts()->create($this->scenario->admin, 'OwnershipWorker');
        $this->factory
            ->roleAssignments()->assign(
                $this->scenario->admin,
                $service,
                $this->ownerRole()->id,
                $this->ownerRole()->version,
                RoleScope::publisher($this->scenario->publisher),
            );
        $scope = RoleScope::publisher($this->scenario->publisher);
        $credential = $this->factory
            ->clientCredentials(86400)->issue(
                $this->scenario->admin,
                $service,
                $scope,
                ['publisher.manage'],
                new DateTimeImmutable('+1 hour'),
            );
        $accounts = $this->scenario->accounts;
        $worker = (new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->scenario->connection]),
            $accounts->limits))->authenticate($credential->secret->reveal(), $accounts->address)->actor;
        $this->denied(fn() => $this->ownership->state($worker, $this->publisher()), 'access.denied');
        $state = $this->ownership->state($this->scenario->owner, $this->publisher());
        $this->denied(
            fn() => $this->ownership->propose(
                $this->scenario->owner,
                $this->publisher(),
                $state->version,
                $state->resourceVersion,
                $service,
            ),
            'ownership.human_recipient_required',
        );
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM ownership_offer'));
    }

    public function testRoleChoicesAreCurrentHeldRolesOnlyAndCannotExposeAnotherScopeOrGlobalCatalogue(): void
    {
        $owner = $this->scenario->owner;
        $page = $this->ownership->roles($owner, $this->publisher(), limit: 1);
        self::assertCount(1, $page->items);
        self::assertNotNull($page->next);
        $next = $this->ownership->roles($owner, $this->publisher(), $page->next, 1);
        self::assertCount(1, $next->items);
        self::assertNull($next->next);
        $keys = [$page->items[0]->key, $next->items[0]->key];
        sort($keys);
        self::assertSame(['calendify.provider', 'calendify.publisher_owner'], $keys);
        $this->denied(fn() => $this->ownership->roles($this->scenario->admin, $this->publisher()),
            'resource.not_found',
        );
        $this->expectExceptionMessage('ownership.invalid_page');
        $this->ownership->roles($owner, $this->publisher(), limit: 51);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->ownership = $this->factory->ownership();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
