<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Catalogue\Persistence\CatalogueQueries;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

/** Publishing targets and acting credentials remain separate in the common account table. */
final class PublishingTargetsTest extends TestCase
{
    private const ACTIONS = [
        'event.create',
        'event.publish',
        'collection.create',
        'collection.publish',
        'category.manage',
        'location.manage',
        'person.manage',
        'media.manage',
        'publisher.manage',
        'content.import_file',
    ];

    private PublicationScenario $scenario;
    private CoreServices $services;
    private string $directory;

    /** @return iterable<string,array{string}> */
    public static function invalidKinds(): iterable
    {
        yield 'integration principal' => ['integration'];
        yield 'unconfirmed human' => ['pending'];
    }

    /** @return iterable<string,array{string}> */
    public static function validKinds(): iterable
    {
        yield 'managed identity' => ['managed'];
    }

    #[DataProvider('invalidKinds')]
    public function testInvalidTargetsCannotAcquireContentMastersMediaImportsRolesOrCredentials(string $kind): void
    {
        $s = $this->scenario;
        $target = $this->invalidTarget($kind);
        $machine = $this->services->serviceAccounts()->create($s->admin, 'CredentialRecipient');
        $media = $this->services->media(new LocalOriginalStorage($this->directory));
        $before = $this->rowCounts();
        $commands = [
            'entry' => fn() => $s->publications->create($s->admin, $this->draft($target, 'entry')),
            'collection' => fn() => $s->publications->create($s->admin, $this->draft($target, 'collection', true)),
            'category' => fn() => $this->services
                ->categories()->create($s->admin, $target, new CategoryDetails('topic', 'Invented topic')),
            'location' => fn() => $this->services
                ->locations()->create($s->admin, $target, new LocationDetails('Invented venue')),
            'person' => fn() => $this->services
                ->people()->create($s->admin, $target, new PersonDetails('Invented speaker')),
            'media' => fn() => $media->upload(
                $s->admin,
                Identity::create(),
                SyntheticImages::png(),
                $this->rights(),
                $target,
            ),
            'import' => fn() => InjectedServices::make(ImportSources::class, [$s->connection, $s->accounts->clock])
                ->register($s->admin, $target, 'invented-source', 'example.format'),
            'role scope' => fn()
                => $this->services
                ->roleAssignments()->assign(
                    $s->admin,
                    $s->owner->id,
                    $s->role('calendify.provider'),
                    $s->accounts->roleVersion($s->role('calendify.provider')),
                    RoleScope::publisher($target),
                ),
            'credential scope' => fn() => $this->services
                ->clientCredentials(3600)->issue(
                    $s->admin,
                    $machine,
                    RoleScope::publisher($target),
                    ['publication.read'],
                    $this->expires(),
                ),
        ];
        foreach ($commands as $name => $command) {
            $this->refused($command, 'role scope' === $name ? 'roles.scope_missing' : 'resource.not_found');
        }
        self::assertSame($before, $this->rowCounts());
        self::assertSame([], iterator_to_array(new FilesystemIterator($this->directory)));
    }

    /** Create an actual integration principal or an unconfirmed registration. */
    private function invalidTarget(string $kind): Identity
    {
        if ('integration' === $kind) {
            return $this->services->serviceAccounts()->create($this->scenario->admin, 'UnavailableIntegration');
        }
        $s = $this->scenario;
        $s->accounts->registration->request(
            new RegistrationInput('UnavailableHuman', 'unconfirmed@example.invalid', $s->accounts::PASSWORD),
            $s->accounts->address,
        );

        return Identity::fromBytes(
            (string) $s->connection->fetchOne("SELECT public_uuid FROM account WHERE username='UnavailableHuman'"),
        );
    }

    /** Row counts of the synthetic test data.
     * @return array<string,int>
     */
    private function rowCounts(): array
    {
        $result = [];
        foreach (
            [
                'account',
                'publication',
                'facet',
                'location',
                'person',
                'media_asset',
                'import_source',
                'role_assignment',
                'api_client_credential',
            ] as $table
        ) {
            $result[$table] = (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }

        return $result;
    }

    /** A public authored definition exercises real type, quota and current scope admission. */
    private function draft(Identity $target, string $slug, bool $collection = false): PublicationDraft
    {
        return new PublicationDraft(
            $target, $collection ? 'calendify.calendar' : 'calendify.event', 'en', 'Invented publication', $slug,
            $collection ? '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}'
                : '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public', 'published', $collection ? null : FixedTimeDefinition::date('2026-11-16'),
        );
    }

    /** Invented rights are independent of the publisher identity. */
    private function rights(): RightsDeclaration
    {
        return new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented rights holder');
    }

    /** The actual credential workflow checks the database clock. */
    private function expires(): DateTimeImmutable
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+30 minutes');
    }

    /** A controlled current scope error must precede any domain or original-file effects. */
    private function refused(callable $operation, string $expected): void
    {
        try {
            $operation();
            self::fail('An invalid or currently unauthorized publishing scope must be rejected.');
        } catch (DomainException $failure) {
            self::assertSame($expected, $failure->getMessage());
        }
    }

    #[DataProvider('invalidKinds')]
    public function testInvalidTargetsAreOpaqueForEditorialAndScopedChoices(string $kind): void
    {
        $s = $this->scenario;
        $target = $this->invalidTarget($kind);
        $media = $this->services->media(new LocalOriginalStorage($this->directory));
        foreach (
            [
                fn() => $this->services->editorialWorkspace()->publisher($s->admin, $target),
                fn() => $this->services->editorialWorkspace()->creation($s->admin, $target, 'calendify.event'),
                fn() => $this->services->categories()->catalogue($s->admin, $target),
                fn() => $this->services->locations()->catalogue($s->admin, $target),
                fn() => $this->services->people()->catalogue($s->admin, $target),
                fn() => $media->assets($s->admin, $target),
                fn() => $media->choices($s->admin, $target),
            ] as $query
        ) {
            $this->refused($query, 'resource.not_found');
        }
        $ids = array_map(static fn($item): string => (string) $item->id,
            $this->services
                ->editorialWorkspace()->publishers($s->admin)->items);
        self::assertNotContains((string) $target, $ids);
        self::assertContains((string) $s->publisher, $ids);
    }

    public function testInvalidPublicMetadataNeverEntersDirectoryCandidatesCountsOrHydration(): void
    {
        $s = $this->scenario;
        $keys = [];
        $wanted = [];
        foreach (['integration', 'pending'] as $kind) {
            $target = $this->invalidTarget($kind);
            $s->connection->executeStatement(
                "UPDATE account SET display_name='Unavailable target',profile_visibility='public' WHERE public_uuid=?",
                [$target->bytes()],
                [ParameterType::BINARY],
            );
            $key = (string) $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$target->bytes()],
                [ParameterType::BINARY],
            );
            $keys[] = $key;
            $wanted[(string) $target] = ['id' => $key, 'visibility' => 'public'];
            $queries = new PublisherQueries($s->connection);
            self::assertNull($queries->key($target));
            self::assertFalse($queries->find($target));
            self::assertNull($this->services->resources()->accounts->profile(null, $target));
        }
        self::assertSame([], (new PublisherQueries($s->connection))->pagePublishers($keys));
        self::assertSame([], (new PublisherQueries($s->connection))->publisherNames($wanted));
        $query = new CatalogueQuery('Unavailable', kind: 'publisher', pageSize: 1);
        self::assertSame([], (new CatalogueQueries($s->connection))->candidates($query, 'publisher', ''));
        $page = $this->services->catalogueReader(str_repeat('invented-target-cursor-', 3))->read(null, $query);
        self::assertSame([], $page->items);
        self::assertSame(0, $page->total);
        self::assertNull($page->nextCursor);
    }

    public function testPersonalAccountCannotDelegatePublisherAdministrationToAnIntegrationAccount(): void
    {
        $s = $this->scenario;
        $machine = $this->services->serviceAccounts()->create($s->admin, 'ActualIntegration');
        $role = $s->role('calendify.publisher_owner');
        $before = $this->rowCounts();
        $this->refused(fn()
            => $this->services->roleAssignments()->assign(
                $s->admin,
                $machine,
                $role,
                $s->accounts->roleVersion($role),
                RoleScope::publisher($s->owner->id),
            ), 'roles.scope_missing');
        self::assertSame($before, $this->rowCounts());
    }

    #[DataProvider('validKinds')]
    public function testRealScopedIntegrationCanStillPublishUnderManagedTargets(string $kind): void
    {
        $s = $this->scenario;
        self::assertSame('managed', $kind);
        $target = $s->publisher;
        $actions = self::ACTIONS;
        $machine = $this->services->serviceAccounts()->create($s->admin, 'ActualIntegration');
        $role = $s->accounts->role($actions);
        $roleId = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $this->services
            ->roleAssignments()->assign(
                $s->admin,
                $machine,
                $roleId,
                $s->accounts->roleVersion($roleId),
                RoleScope::publisher($target),
            );
        $issued = $this->services
            ->clientCredentials(3600)->issue(
                $s->admin,
                $machine,
                RoleScope::publisher($target),
                $actions,
                $this->expires(),
            );
        $actor = InjectedServices::make(ClientLoginWorkflow::class, [$s->connection])->authenticate(
            $issued->secret,
        )->actor;
        self::assertEquals($machine, $actor->id);
        self::assertNotNull($actor->clientCredential);
        $entry = $s->publications->create($actor, $this->draft($target, 'integration-entry'));
        $collection = $s->publications->create($actor, $this->draft($target, 'integration-collection', true));
        self::assertNotNull($s->publications->get(null, $entry->id));
        self::assertNotNull($s->publications->get(null, $collection->id));
        $this->services->categories()->create($actor, $target, new CategoryDetails('topic', 'Invented topic'));
        $this->services->locations()->create($actor, $target, new LocationDetails('Invented venue'));
        $this->services->people()->create($actor, $target, new PersonDetails('Invented speaker'));
        $media = $this->services->media(new LocalOriginalStorage($this->directory));
        self::assertSame(
            'ready',
            $media->upload($actor, Identity::create(), SyntheticImages::png(), $this->rights(), $target)->state,
        );
        $sources = InjectedServices::make(ImportSources::class, [$s->connection, $s->accounts->clock]);
        $source = $sources->register($actor, $target, 'integration-source', 'example.format');
        self::assertEquals($source, $sources->current($actor, $source->id));
        self::assertSame(2, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        $s->connection->delete(
            'role_assignment',
            [
                'account_id' => $s->connection->fetchOne(
                    'SELECT id FROM account WHERE public_uuid=?',
                    [$machine->bytes()],
                    [ParameterType::BINARY],
                ),
            ],
        );
        $this->refused(fn() => $s->publications->create($actor, $this->draft($target, 'revoked-editor')),
            'access.denied');
        self::assertSame(2, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
        $this->scenario->accounts->grant($this->scenario->admin, $this->scenario->accounts->role(self::ACTIONS));
        $this->services = new CoreServices($this->scenario->connection, $this->scenario->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-publishing-targets-' . bin2hex(random_bytes(12));
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
        if (is_dir($this->directory)) {
            foreach (new FilesystemIterator($this->directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}
