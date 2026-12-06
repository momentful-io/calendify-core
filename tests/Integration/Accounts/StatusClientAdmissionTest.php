<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Operations\Dto\ImportSourceRevision;
use Calendify\Core\Api\Publishing\Dto\PublicationStatus;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Tests\Fixtures\Accounts\ClientAuthorityScenario;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices;
use Calendify\Core\Tests\Fixtures\Importing\InventedImportDocument;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Current integration-client assertions use the actual credential/role intersection on status reads. */
final class StatusClientAdmissionTest extends TestCase
{
    private PublicationScenario $s;
    private ClientAuthorityScenario $client;
    private Identity $source;
    private Identity $run;
    private Identity $entry;

    /** @return iterable<string,array{string}> */
    public static function statuses(): iterable
    {
        foreach (['source', 'run', 'moderation'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('statuses')]
    public function testCurrentClientScopeAdmissionAndCommittedRevocations(string $name): void
    {
        $actions = ['content.import_file', 'publication.status'];
        $actor = $this->client->credential($actions);
        $current = $this->readStatus($name, $actor);
        self::assertSame('1', $current instanceof ImportRunView ? $current->sourceVersion : $current->version);
        self::assertFalse($this->s->connection->isTransactionActive());
        $this->refused(fn() => $this->readStatus($name, $this->client->credential(['publication.read'])),
            'access.denied');
        $other = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])
            ->createManaged($this->s->owner, 'Other status scope');
        $this->refused(fn() => $this->readStatus($name, $this->client->credential($actions, publisher: $other->id)),
            'access.denied');
        $this->s->connection->executeStatement(
            'UPDATE api_client_credential SET revoked_at=UTC_TIMESTAMP(6) WHERE public_uuid=?',
            [$actor->clientCredential?->bytes()],
        );
        $this->refused(fn() => $this->readStatus($name, $actor), 'authentication.no_longer_valid');
        $fresh = $this->client->credential($actions);
        self::assertEquals($current, $this->readStatus($name, $fresh));
        $this->s->connection->executeStatement(
            'DELETE FROM role_assignment WHERE account_id=?',
            [$this->s->accounts->internal($fresh)],
        );
        $this->refused(fn() => $this->readStatus($name, $fresh), 'access.denied');
    }

    private function readStatus(string $name, AuthenticatedAccount $actor): ImportSourceRevision
    |ImportRunView
    |PublicationStatus
    {
        $imports = (new ImportServices())->create($this->s->connection, $this->s->accounts->clock, [new EventType()]);

        return match ($name) {
            'source' => $imports->sources->current($actor, $this->source),
            'run' => $imports->runs->current($actor, $this->source, $this->run),
            'moderation' => (new CoreServices($this->s->connection, $this->s->accounts->clock))
                ->moderationInspection()->status($actor, $this->entry),
            default => throw new LogicException('test.unknown_status'),
        };
    }

    private function refused(Closure $read, string $code): void
    {
        try {
            $read();
            self::fail('Current client admission must refuse ' . $code);
        } catch (OperationFailed $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testLoginMethodsRemainHumanOnlyEvenWithAValidClientAssertion(): void
    {
        $actor = $this->client->credential(['publication.read']);
        $proofs = (new SecurityServices(
            $this->s->connection,
            $this->s->accounts->clock,
            sys_get_temp_dir() . '/client-status-proof',
            str_repeat('synthetic-client-status-', 3),
        ))->providerProofs([]);
        $this->refused(fn() => $proofs->loginMethods($actor), 'account.reauthentication_failed');
        self::assertFalse($this->s->connection->isTransactionActive());
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        $this->client = new ClientAuthorityScenario(
            $this->s,
            ['content.import_file', 'publication.status', 'publication.read'],
        );
        $this->entry = $this->s->event()->id;
        $imports = (new ImportServices())->create($this->s->connection, $this->s->accounts->clock, [new EventType()]);
        $this->source = $imports->sources->register(
            $this->s->owner,
            $this->s->publisher,
            'client.status',
            'synthetic.notes:1',
        )->id;
        $this->run = Identity::create();
        $imports->runs->begin(
            $this->s->owner,
            $this->source,
            $this->run,
            '1',
            InventedImportDocument::create($this->s->publisher),
        );
    }

    protected function tearDown(): void
    {
        $this->s->connection->close();
    }
}
