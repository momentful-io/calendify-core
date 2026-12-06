<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use LogicException;

/**
 * @internal
 */
final readonly class ModerationWorkflow
{
    public function __construct(
        private OperationLog $operationLog,
        private Persistence\PublicationQueries $publicationQueries,
        private PublicationChangeMaintenance $classificationMaintenance,
    ) {}

    /** @param array<string,mixed> $row */
    public function eligibility(
        array $row,
        AccountAuthority $account,
        Identity $id,
        string $version,
        bool $eligible,
        string $reason,
        DateTimeImmutable $now,
    ): PublicationRevision {
        if ((string) $row['version'] !== $version) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $queries = $this->publicationQueries;
        $queries->discoveryEligibility((string) $row['id'], $eligible);
        $queries->advance((string) $row['id'], $now);
        $this->classificationMaintenance->invalidate([(string) $row['id']]);
        $current = $queries->version((string) $row['id']);
        $this->operationLog->record(
            $eligible ? 'discovery.enable' : 'discovery.disable',
            'success',
            $now,
            $account,
            $id,
            $reason,
            $current,
            (string) $row['access_version'],
        );

        return new PublicationRevision($id, $current);
    }

    /** @param array<string, mixed> $row */
    public function apply(
        array $row,
        AccountAuthority $account,
        Identity $id,
        string $version,
        string $reason,
        string $action,
        string $state,
        DateTimeImmutable $now,
    ): PublicationRevision {
        if ((string) $row['version'] !== $version) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $this->publicationQueries->setModeration($state, $now, $row);
        $this->classificationMaintenance->invalidate([(string) $row['id']]);
        $current = $this->publicationQueries->moderationVersions($row);
        if (false === $current) {
            throw new LogicException('moderation.target_disappeared');
        }
        $this->operationLog->record(
            'moderation.' . $action,
            'success',
            $now,
            $account,
            $id,
            $reason,
            (string) $current['version'],
            (string) $current['access_version'],
        );

        return new PublicationRevision($id, (string) $current['version']);
    }
}
