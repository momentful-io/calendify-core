<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\IdentityAccess\Dto\Account;
use Calendify\Core\Api\IdentityAccess\Dto\AccountProfile;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\Publishing\Dto\Collection;
use Calendify\Core\Api\Publishing\Dto\Entry as Content;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Configuration\RegistrationConfiguration;
use Calendify\Core\Tests\Fixtures\Accounts\RecordingConfirmations;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices as ImportFactory;
use Calendify\Core\Tests\Fixtures\Importing\InventedImportDocument;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Consuming code uses only public Core types; fixture creation alone owns privileged synthetic SQL. */
final class PublicPackageApiTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;

    public function testTypedResourcesMembershipAndCompleteCalendarUseThePublicBoundary(): void
    {
        $s = $this->scenario;
        $reader = $this->factory->collectionOccurrences(str_repeat('synthetic-cursor-', 3));
        $core = $this->factory->resources(occurrences: $reader);
        self::assertInstanceOf(CalendifyApi::class, $core);
        self::assertSame($reader, $core->occurrences);
        self::assertNull($core->authentication->apiSessions);
        self::assertNull($core->authentication->clientTokens);
        self::assertNull($this->factory->resources()->occurrences);
        self::assertInstanceOf(Account::class, $core->accounts->current($s->owner));
        self::assertInstanceOf(AccountProfile::class, $core->accounts->profile($s->owner, $s->publisher));
        $event = $core->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Public API event',
                'api-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        );
        $calendar = $core->collections->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher, 'calendify.calendar', 'en', 'Public API calendar', 'api-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'public', 'published',
            ),
        );
        self::assertInstanceOf(Content::class, $core->entries->get(null, $event->id));
        self::assertInstanceOf(Collection::class, $core->collections->get(null, $calendar->id));
        $membership = $core->collections->attach(
            $s->owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $calendar->version,
        );
        self::assertSame('2', $membership->collectionVersion);
        $current = $core->entries->currentVersion($s->owner, $event->id);
        $core->entries->update(
            $s->owner,
            $event->id,
            $current->version,
            EntryPatch::in('en')->withMainCollection($calendar->id),
        );
        $page = $core->occurrences->read(
            null,
            $calendar->id,
            new OccurrenceQuery('2026-11-01', '2026-11-03', 'Europe/Berlin', 'en', 20),
        );
        self::assertCount(1, $page->items);
        self::assertSame((string) $event->id, (string) $page->items[0]->target->publication);
        self::assertSame('Public API event', $page->items[0]->publication->title);
        self::assertNull($page->nextCursor);
    }

    public function testFacadePreservesBlindManagerWriteWithoutAddingAnAuthorizedRead(): void
    {
        $s = $this->scenario;
        $private = $s->event(visibility: 'private');
        $manager = $s->editor('Blind', ['event.manage']);
        $entries = $this->factory->resources()->entries;
        $write = $entries->update(
            $manager,
            $private->id,
            $private->version,
            EntryPatch::in('en')->withTitle('Changed through public API'),
        );
        self::assertSame('2', $write->version);
        self::assertNull($entries->get($manager, $private->id));
        self::assertSame('Changed through public API', $entries->get($s->owner, $private->id)?->title);
    }

    public function testPublicImportAssemblyRetainsDurableProgressAndReplay(): void
    {
        $s = $this->scenario;
        $imports = (new ImportFactory())->create(
            $s->connection,
            $s->accounts->clock,
            [new EventType(), new CalendarType()],
        );
        $source = $imports->sources->register($s->owner, $s->publisher, 'invented-source', 'synthetic.notes:1');
        $document = InventedImportDocument::create($s->publisher, 7);
        $run = Identity::create();
        $first = $imports->runs->begin($s->owner, $source->id, $run, $source->version, $document);
        self::assertSame([0, 7], [$first->nextGraph, $first->graphCount]);
        $advanced = $imports->runs->advance($s->owner, $source->id, $run, 0, $document);
        self::assertSame([1, '2'], [$advanced->nextGraph, $advanced->sourceVersion]);
        self::assertEquals($advanced, $imports->runs->advance($s->owner, $source->id, $run, 0, $document));
    }

    public function testPublicSecurityAssemblyPreservesRegistrationAndNativeVersusApiPurpose(): void
    {
        $s = $this->scenario;
        $security = new SecurityFactory(
            $s->connection, $s->accounts->clock,
            $s->accounts->securityDirectory . '/public-api', str_repeat('synthetic-only-limiter-', 2),
        );
        $dummyHash = $s->accounts->hasher->hash('synthetic non-account dummy');
        $mail = new RecordingConfirmations($s->connection);
        $registration = $security->registration(
            $s->accounts->hasher,
            $mail,
            new RegistrationConfiguration(blockedPasswords: ['password123']),
        );
        $registration->request(
            new RegistrationInput('PublicApi', 'public-api@example.invalid', TestAccounts::PASSWORD),
            $s->accounts->address,
        );
        self::assertCount(1, $mail->messages);
        $id = $registration->confirm($mail->messages[0]->token->reveal(), $s->accounts->address);
        $nativeStart = time();
        $native = $security
            ->nativeSessions($s->accounts->hasher, $dummyHash)->password(
                'PublicApi',
                TestAccounts::PASSWORD,
                $s->accounts->address,
            );
        self::assertSame((string) $id, (string) $native->actor->id);
        self::assertGreaterThanOrEqual($nativeStart + 43200, $native->expiresAt->getTimestamp());
        self::assertLessThanOrEqual(time() + 43200, $native->expiresAt->getTimestamp());
        $key = sodium_crypto_sign_keypair();
        $private = sodium_crypto_sign_secretkey($key);
        $public = ['synthetic' => sodium_crypto_sign_publickey($key)];
        $humanStart = time();
        $human = $security
            ->humanAccess(
                $s->accounts->hasher,
                $dummyHash,
                'https://core.example.invalid',
                'synthetic-api',
                'synthetic',
                $private,
                $public,
            )
            ->password('PublicApi', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertGreaterThanOrEqual($humanStart + 2592000, $human->refreshExpiresAt->getTimestamp());
        self::assertLessThanOrEqual(time() + 2592000, $human->refreshExpiresAt->getTimestamp());
        $access = $security->apiAccess('https://core.example.invalid', 'synthetic-api', 'synthetic', $private, $public);
        self::assertSame((string) $id, (string) $access->authenticate($human->access->reveal())->id);
        $this->factory->resources()->accounts->logoutEverywhere($human->actor);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('authentication.invalid');
        $access->authenticate($human->access->reveal());
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
