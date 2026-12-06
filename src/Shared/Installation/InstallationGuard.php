<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Installation;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Module\Accounts\Authentication\AccountKeys;
use Calendify\Core\Shared\Time\TimeDataVersion;

/** The shared lock makes maintenance/policy changes wait for active operations.
 * @internal
 */
final readonly class InstallationGuard
{
    public function __construct(
        private SchemaMigrations $schemaMigrations,
        private Persistence\InstallationQueries $installationQueries,
    ) {}

    /** Derived bounds cannot be read under a different time-data installation. */
    public function checkTemporal(): string
    {
        $this->check();
        $version = (new TimeDataVersion())->current();
        if ($this->installationQueries->timeVersion() !== $version) {
            throw new OperationFailed(
                'time.data_upgrade_required',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }

        return $version;
    }

    public function check(): void
    {
        $this->checkStorage();
    }

    /** Storage admission shared by ordinary operations and explicit maintenance. */
    public function checkStorage(): void
    {
        $this->schemaMigrations->assertCurrent();
        $row = $this->installationQueries->installationState();
        if (false === $row || $row['normalization_policy'] !== (new AccountKeys())->policyIdentifier()
            || Persistence\InstallationQueries::STORAGE_CONTRACT !== $row['storage_contract']
            || (bool) $row['maintenance']) {
            throw new OperationFailed(
                'installation.incompatible_or_maintenance',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
    }
}
