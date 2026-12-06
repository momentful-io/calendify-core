<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Publishing\EditorialWorkspace;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorialWorkspaceTest extends TestCase
{
    private PublicationScenario $scenario;
    private EditorialWorkspace $workspace;

    /** @return list<array{int}> */
    public static function invalidLimits(): array
    {
        return [[0], [101]];
    }

    public function testCurrentAccountCreationHintTracksRealGrantAndRevocationWithoutBecomingAuthority(): void
    {
        $s = $this->scenario;
        $actor = $s->accounts->active('NavigationReader', 'navigation-reader@example.invalid');
        $accounts = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock]);
        self::assertFalse($accounts->current($actor)->canCreatePublisher);
        $roles = InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock]);
        $grant = $roles->assign(
            $s->admin,
            $actor->id,
            $s->role('calendify.provider'),
            TestAccounts::roleVersionFor($s->connection, $s->role('calendify.provider')),
            RoleScope::global(),
        );
        $this->denied(fn() => $accounts->current($actor), 'authentication.no_longer_valid');
        $actor = $s->accounts->login->password('NavigationReader', TestAccounts::PASSWORD, $s->accounts->address);
        $before = $accounts->current($actor);
        self::assertTrue($before->canCreatePublisher);
        $this->workspace->publisherCreation($actor);
        $roles->revoke($s->admin, $grant);
        $this->denied(fn() => $accounts->current($actor), 'authentication.no_longer_valid');
        $actor = $s->accounts->login->password('NavigationReader', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse($accounts->current($actor)->canCreatePublisher);
        self::assertTrue($before->canCreatePublisher, 'A snapshot is a presentation hint, never continuing authority.');
        $this->denied(fn() => $this->workspace->publisherCreation($actor), 'access.denied');
    }

    private function denied(Closure $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected Core denial.');
        } catch (DomainException $error) {
            self::assertSame($code, $error->getMessage());
        }
    }

    public function testContextualNavigationReturnsOnlyCurrentReadableEditingCapabilities(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $private = $s->event('private-navigation', 'private');
        $visitor = $s->accounts->active('ContextVisitor', 'context-visitor@example.invalid');
        self::assertNotNull($this->workspace->editableItem($s->owner, $event->id));
        self::assertNull($this->workspace->editableItem($visitor, $event->id));
        self::assertNull($this->workspace->editableItem($visitor, $private->id));
        self::assertNull($this->workspace->editableItem($s->owner, Identity::create()));
        $this->denied(fn() => $this->workspace->item($visitor, $event->id), 'access.denied');
    }

    public function testOwnerOverviewUsesCurrentCapabilitiesAndPublicReferences(): void
    {
        $s = $this->scenario;
        $page = $this->workspace->publishers($s->owner);
        self::assertTrue($page->canCreatePublisher);
        self::assertCount(1, $page->items);
        $publisher = $this->workspace->publisher($s->owner, $s->publisher);
        self::assertSame((string) $s->publisher, (string) $publisher->id);
        self::assertSame('Invented membership publisher', $publisher->name);
        self::assertTrue($publisher->canRename);
        self::assertSame(['calendify.event', 'calendify.calendar'], $publisher->publishableTypes);
        self::assertSame(['calendify.event', 'calendify.calendar'],
            array_map(static fn($type) => $type->key, $publisher->creatable));
        self::assertNull($page->nextAfter);
    }

    public function testNoEditorialGrantMeansNoPublisherOrPrivateText(): void
    {
        $s = $this->scenario;
        $s->event(visibility: 'private');
        $actor = $s->accounts->active('Visitor', 'visitor@example.invalid');
        $page = $this->workspace->publishers($actor);
        self::assertSame([], $page->items);
        self::assertFalse($page->canCreatePublisher);
        $this->denied(fn() => $this->workspace->publisher($actor, $s->publisher), 'resource.not_found');
        $this->denied(fn() => $this->workspace->publications($actor, $s->publisher), 'resource.not_found');
    }

    public function testCreateOnlyDelegateGetsPublisherReferenceWithoutItsPrivateName(): void
    {
        $s = $this->scenario;
        $actor = $s->editor('Writer', ['event.create']);
        $page = $this->workspace->publishers($actor);
        self::assertCount(1, $page->items);
        $publisher = $this->workspace->publisher($actor, $s->publisher);
        self::assertNull($publisher->name);
        self::assertNull($publisher->version);
        self::assertFalse($publisher->canRename);
        self::assertSame([], $publisher->publishableTypes);
        self::assertSame(['calendify.event'], array_map(static fn($type) => $type->key, $publisher->creatable));
        self::assertSame([], $this->workspace->publications($actor, $s->publisher)->items);
    }

    public function testPublicationScopedDelegateSeesOnlyItsEditableTarget(): void
    {
        $s = $this->scenario;
        $one = $s->event('one', 'private');
        $two = $s->event('two', 'private');
        $s->calendar();
        $actor = $this->delegate([$one->id], ['event.manage', 'publication.read_private']);
        $publishers = $this->workspace->publishers($actor);
        self::assertCount(1, $publishers->items);
        self::assertNull($publishers->items[0]->name);
        $page = $this->workspace->publications($actor, $s->publisher);
        self::assertCount(1, $page->items);
        self::assertSame((string) $one->id, (string) $page->items[0]->id);
        self::assertSame('Invented event', $page->items[0]->title);
        self::assertFalse($page->items[0]->canPublish);
        self::assertNull($page->items[0]->preview);
        self::assertSame('Invented event', $this->workspace->item($actor, $one->id)->preview?->title);
        $this->denied(fn() => $this->workspace->item($actor, $two->id), 'resource.not_found');
    }

    /**
     * @param list<Identity> $targets
     * @param list<string> $actions
     */
    private function delegate(array $targets, array $actions): AuthenticatedAccount
    {
        $s = $this->scenario;
        $actor = $s->accounts->active('Delegate', 'delegate@example.invalid');
        $role = $s->accounts->role($actions);
        $uuid = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        foreach ($targets as $target) {
            InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock])->assign(
                $s->admin,
                $actor->id,
                $uuid,
                TestAccounts::roleVersionFor($s->connection, $uuid),
                RoleScope::publication($target),
            );
        }

        return $s->accounts->login->password('Delegate', TestAccounts::PASSWORD, $s->accounts->address);
    }

    public function testBlindManagerGetsNoTitleBodyPayloadTypeOrAudienceHydration(): void
    {
        $s = $this->scenario;
        $event = $s->event(visibility: 'private');
        $actor = $s->editor('Blind', ['event.manage']);
        $log = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $log);
        try {
            $workspace = InjectedServices::make(EditorialWorkspace::class, [$connection, $s->types]);
            $page = $workspace->publications($actor, $s->publisher);
            $item = $workspace->item($actor, $event->id);
            self::assertCount(1, $page->items);
            self::assertNull($page->items[0]->title);
            self::assertSame((string) $event->id, (string) $item->id);
            self::assertSame('1', $item->version);
            foreach (['title', 'titleLocale', 'type', 'kind', 'state', 'visibility', 'preview'] as $field) {
                self::assertNull($item->$field);
            }
            self::assertFalse($item->canPublish);
            $queries = implode("\n", $log->statements);
            self::assertStringNotContainsString('publication_text', $queries);
            self::assertStringNotContainsString('SELECT attributes', $queries);
            self::assertStringNotContainsString('SELECT name', $queries);
        } finally {
            $connection->close();
        }
    }

    public function testHeldOwnerGetsOnlyManagementMetadata(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        InjectedServices::make(Moderation::class, [$s->connection, $s->accounts->clock])->hold(
            $s->admin,
            $event->id,
            '1',
            'Invented local moderation reason',
        );
        $item = $this->workspace->item($s->owner, $event->id);
        self::assertSame('2', $item->version);
        self::assertNull($item->title);
        self::assertNull($item->preview);
        self::assertNull($s->publications->get($s->owner, $event->id));
    }

    public function testFilteringPrecedesKeysetPaginationAndCalendarRightsStaySeparate(): void
    {
        $s = $this->scenario;
        $one = $s->event('one');
        $s->calendar();
        $s->event('invisible');
        $two = $s->event('two');
        $actor = $this->delegate([$one->id, $two->id], ['event.manage']);
        $first = $this->workspace->publications($actor, $s->publisher, limit: 1);
        self::assertCount(1, $first->items);
        self::assertSame((string) $one->id, (string) $first->items[0]->id);
        self::assertSame((string) $one->id, $first->nextAfter);
        $last = $this->workspace->publications(
            $actor,
            $s->publisher,
            after: Identity::fromString($first->nextAfter),
            limit: 1,
        );
        self::assertCount(1, $last->items);
        self::assertSame((string) $two->id, (string) $last->items[0]->id);
        self::assertNull($last->nextAfter);
    }

    public function testCurrentRoleFactsAreNotCachedAcrossQueries(): void
    {
        $s = $this->scenario;
        $s->event();
        $actor = $s->editor('Editor', ['event.manage']);
        self::assertCount(1, $this->workspace->publishers($actor)->items);
        $key = (string) $s->connection->fetchOne(
            'SELECT r.role_key FROM role r JOIN role_assignment a ON a.role_id=r.id WHERE a.account_id=?',
            [$s->accounts->internal($actor)],
        );
        $rules = FixturePolicies::roles($s->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->define($key, []);
        self::assertSame([], $this->workspace->publishers($actor)->items);
        $this->denied(fn() => $this->workspace->publications($actor, $s->publisher), 'resource.not_found');
    }

    public function testInstalledTypeFilteringPrecedesPagination(): void
    {
        $s = $this->scenario;
        $s->event('before');
        $calendar = $s->calendar();
        $s->event('after');
        $page = $this->workspace->publications($s->owner, $s->publisher, limit: 1, type: 'calendify.calendar');
        self::assertCount(1, $page->items);
        self::assertSame((string) $calendar->id, (string) $page->items[0]->id);
        self::assertNull($page->nextAfter);
        $this->denied(fn() => $this->workspace->publications($s->owner, $s->publisher, type: 'example.disabled'),
            'type.unavailable');
    }

    public function testStaleActorIsDeniedBeforeEditorialHydration(): void
    {
        $s = $this->scenario;
        $s->event(visibility: 'private');
        $actor = $s->editor('Editor', ['event.manage']);
        $assignment = Identity::fromBytes(
            (string) $s->connection->fetchOne(
                'SELECT public_uuid FROM role_assignment WHERE account_id=?',
                [$s->accounts->internal($actor)],
            ),
        );
        InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock])->revoke(
            $s->admin,
            $assignment,
        );
        $this->denied(fn() => $this->workspace->publishers($actor), 'authentication.no_longer_valid');
    }

    public function testMachinePurposeCannotOpenTheInteractiveAuthoringWorkspace(): void
    {
        $owner = $this->scenario->owner;
        $assertion = new AuthenticatedAccount(
            $owner->id, $owner->securityVersion, clientCredential: Identity::create(),
        );
        $this->denied(fn() => $this->workspace->publishers($assertion), 'access.denied');
    }

    public function testConfiguredActionMatchingIsExact(): void
    {
        $s = $this->scenario;
        $s->event(visibility: 'private');
        $actor = $s->editor('Editor', ['event.manage']);
        $key = (string) $s->connection->fetchOne(
            'SELECT r.role_key FROM role r JOIN role_assignment a ON a.role_id=r.id WHERE a.account_id=?',
            [$s->accounts->internal($actor)],
        );
        $rules = FixturePolicies::roles($s->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->define($key, ['EVENT.MANAGE']);
        self::assertSame([], $this->workspace->publishers($actor)->items);
        $this->denied(fn() => $this->workspace->publications($actor, $s->publisher), 'resource.not_found');
    }

    public function testDisabledTypeRemainsInspectableButCannotBeEditedOrListedAsEditable(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $types = new TypeRegistry([]);
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$s->connection, $types]);
        self::assertSame([], $workspace->publications($s->owner, $s->publisher)->items);
        $this->denied(fn() => $workspace->item($s->owner, $event->id), 'type.unavailable');
        $view = InjectedServices::make(Publications::class, [$s->connection, $s->accounts->clock, $types])->get(
            null,
            $event->id,
        );
        self::assertSame('Invented event', $view?->title);
        self::assertFalse($view->typeAvailable);
    }

    public function testFieldWiseFallbackReportsEffectiveLanguagesAndPreservesExplicitEmpty(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $id = $s->internal($event->id);
        $s->connection->update(
            'publication_text',
            ['summary' => 'English summary', 'body' => 'English body'],
            ['publication_id' => $id, 'locale' => 'en'],
        );
        $s->connection->insert(
            'publication_text',
            ['publication_id' => $id, 'locale' => 'fr', 'title' => 'Événement inventé', 'summary' => null, 'body' => ''],
        );
        $view = $s->publications->get(null, $event->id, 'fr-CA');
        self::assertSame('Événement inventé', $view?->title);
        self::assertSame('English summary', $view->summary);
        self::assertSame('', $view->body);
        self::assertSame(['title' => 'fr', 'summary' => 'en', 'body' => 'fr'], $view->textLocales);
        $page = $this->workspace->publications($s->owner, $s->publisher, 'fr-CA');
        self::assertSame('fr', $page->items[0]->titleLocale);
        self::assertSame($view->title, $page->items[0]->title);
    }

    #[DataProvider('invalidLimits')]
    public function testInvalidPageSizesAreRejected(int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->workspace->publishers($this->scenario->owner, limit: $limit);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->workspace = InjectedServices::make(
            EditorialWorkspace::class,
            [$this->scenario->connection, $this->scenario->types],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
