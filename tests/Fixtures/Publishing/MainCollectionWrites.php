<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\MainCollectionWorkflow;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/** Explicit transaction boundary for tests targeting the already-locked Main writer directly. */
final readonly class MainCollectionWrites
{
    private TransactionManager $transactions;
    private MainCollectionWorkflow $changes;

    public function __construct(private Connection $connection, ClockInterface $clock, TypeRegistry $types)
    {
        FixturePolicies::configure($connection, ['clock' => $clock, 'types' => $types]);
        $scope = InjectedServices::forConnection($connection);
        $this->transactions = InjectedServices::make(TransactionManager::class, [$connection], $scope);
        $this->changes = InjectedServices::make(MainCollectionWorkflow::class, [$connection, $clock, $types], $scope);
    }

    public function set(
        AuthenticatedAccount $actor,
        Identity $content,
        string $version,
        ?Identity $collection,
    ): PublicationRevision {
        FixturePolicies::availability($this->connection)->require('collection.main');

        return $this->transactions->run(
            fn(): PublicationRevision => $this->changes->set($actor, $content, $version, $collection),
        );
    }
}
