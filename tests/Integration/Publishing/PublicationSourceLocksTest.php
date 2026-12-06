<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Orchestration\Persistence\PublicationSourceLocks;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use PHPUnit\Framework\TestCase;

final class PublicationSourceLocksTest extends TestCase
{
    public function testSourceAttachedBeforeTargetLockRetriesAgainstTheCurrentSourceSet(): void
    {
        $scenario = new PublicationScenario();
        $other = SyntheticDatabase::connect();
        try {
            $entry = $scenario->event()->id;
            $second = $scenario->calendar('second')->id;
            $attempts = 0;
            $captured = InjectedServices::make(TransactionManager::class, [$scenario->connection])->run(
                function () use ($scenario, $other, $entry, $second, &$attempts): array {
                    ++$attempts;
                    $locks = new PublicationSourceLocks($scenario->connection);
                    $captured = $locks->acquire($entry);
                    self::assertNotNull($captured);
                    if (1 === $attempts) {
                        self::assertSame([], $captured['roots']);
                        // A real competing parent edit commits after our source snapshot
                        // and before we own the target publication write lock.
                        InjectedServices::make(
                            Memberships::class,
                            [$other, $scenario->accounts->clock, $scenario->types],
                        )->attach(
                            $scenario->owner,
                            Identity::create(),
                            new MembershipDraft($second, $entry),
                            $scenario->version($second),
                        );
                    }
                    self::assertIsArray(
                        InjectedServices::make(PublicationAccess::class, [$scenario->connection])->metadata(
                            $entry,
                            true,
                        ),
                    );
                    $locks->validate($captured);

                    return $captured;
                },
            );
            self::assertSame(2, $attempts);
            self::assertCount(1, $captured['roots']);
            self::assertSame('1', $scenario->version($entry));
            self::assertFalse($scenario->connection->isTransactionActive());
        } finally {
            if ($scenario->connection->isTransactionActive()) {
                $scenario->connection->rollBack();
            }
            $other->close();
            $scenario->connection->close();
        }
    }
}
