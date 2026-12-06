<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\Host\GuardedSessionWritesInterface as NativeSessionWritesInterface;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Tests\Fixtures\Accounts\RecordingNativeSessionWriter;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use Doctrine\DBAL\Exception\RetryableException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NativeSessionWritesTest extends TestCase
{
    private PublicationScenario $scenario;
    private NativeSessionWritesInterface $writes;

    public function testUnboundAndRevokedAssertionsNeverEnterTheHostWriter(): void
    {
        $writer = new RecordingNativeSessionWriter();
        try {
            $this->writes->write($this->scenario->owner, $writer);
            self::fail('An assertion without a live family wrote private session state.');
        } catch (AuthenticationDenied) {
            self::assertSame(0, $writer->writes);
        }
        $store = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection]);
        $session = $store->begin($this->scenario->owner);
        $this->writes->write($session->actor, $writer);
        self::assertSame(1, $writer->writes);
        $store->logout($session->actor);
        try {
            $this->writes->write($session->actor, $writer);
            self::fail('A revoked family recreated private session state.');
        } catch (AuthenticationDenied) {
            self::assertSame(1, $writer->writes);
        }
    }

    public function testAccountGuardSpansTheHostWriteAgainstConcurrentErasureState(): void
    {
        $session = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection])->begin(
            $this->scenario->owner,
        );
        $other = SyntheticDatabase::connect();
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
        $blocked = false;
        $writer = new RecordingNativeSessionWriter();
        $account = $this->scenario->accounts->internal($this->scenario->owner);
        $writer->duringWrite = static function () use ($other, $account, &$blocked): void {
            try {
                $other->executeStatement("UPDATE account SET state='erasing' WHERE id=?", [$account]);
                self::fail('Erasure state crossed the active private-session file write.');
            } catch (RetryableException) {
                $blocked = true;
            }
        };
        try {
            $this->writes->write($session->actor, $writer);
            self::assertTrue($blocked);
            self::assertSame(1, $writer->writes);
            self::assertSame('active', $other->fetchOne('SELECT state FROM account WHERE id=?', [$account]));
        } finally {
            $other->close();
        }
    }

    public function testRetryableFailureAfterHostEffectCannotRepeatThatEffect(): void
    {
        $session = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection])->begin(
            $this->scenario->owner,
        );
        $writer = new RecordingNativeSessionWriter();
        $writer->duringWrite = static function (): void {
            throw new class ('synthetic.host_write_retryable') extends RuntimeException implements
                RetryableException {};
        };
        try {
            $this->writes->write($session->actor, $writer);
            self::fail('The retryable host interruption was acknowledged as successful.');
        } catch (RetryableException) {
            self::assertSame(1, $writer->writes);
        }
        $writer->duringWrite = null;
        $this->writes->write($session->actor, $writer);
        self::assertSame(2, $writer->writes);
    }

    public function testRevocationAfterAnEarlierSnapshotIsRecheckedBeforeAnyHostWrite(): void
    {
        $session = InjectedServices::make(SessionWorkflow::class, [$this->scenario->connection])->begin(
            $this->scenario->owner,
        );
        $clock = $this->scenario->accounts->clock;
        $this->scenario->connection->close();
        $results = TransactionInterleaving::afterSnapshot(
            static function () use ($session): string {
                $connection = SyntheticDatabase::connect();
                try {
                    InjectedServices::make(SessionWorkflow::class, [$connection])->logout($session->actor);

                    return 'revoked';
                } finally {
                    $connection->close();
                }
            },
            static function (InstallationQueryGate $gate) use ($session, $clock): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                $writer = new RecordingNativeSessionWriter();
                try {
                    (new CoreFactory($connection, $clock))->nativeSessionWrites()->write($session->actor, $writer);

                    return 'written';
                } catch (AuthenticationDenied) {
                    return 'denied:' . $writer->writes;
                } finally {
                    $connection->close();
                }
            },
        );
        self::assertSame(['revoked', 'denied:0'], $results);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->writes = (new CoreFactory(
            $this->scenario->connection, $this->scenario->accounts->clock,
        ))->nativeSessionWrites();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
