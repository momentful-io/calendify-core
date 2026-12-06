<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationView;
use Calendify\Core\Api\Publishing\Dto\PublicationStatus;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;

/** Status emits its best-effort audit immediately in the ordinary read scope.
 * Held-body inspection requires its audit after commit; logging failure prevents body delivery.
 *
 * @internal
 */
final readonly class ModerationReader
{
    public function __construct(
        private OperationLog $operationLog,
        private PublicationViewMapper $publicationWorkflow,
    ) {}

    /** @param array<string, mixed> $row */
    public function status(
        array $row,
        AccountAuthority $account,
        Identity $id,
        DateTimeImmutable $now,
    ): PublicationStatus {
        $this->operationLog->record(
            'moderation.status',
            'success',
            $now,
            $account,
            $id,
            null,
            (string) $row['version'],
            (string) $row['access_version'],
        );

        return new PublicationStatus(
            $id, (string) $row['state'], (string) $row['moderation_state'], (string) $row['version'],
            'collection' === $row['kind'] ? (bool) $row['discovery_eligible'] : null,
        );
    }

    /** @param array<string, mixed> $row */
    public function inspect(
        array $row,
        AccountAuthority $account,
        Identity $id,
        string $reason,
        string $locale,
        bool $available,
        DateTimeImmutable $now,
    ): PublicationView {
        if ('held' !== $row['moderation_state']) {
            throw new OperationFailed('moderation.not_held');
        }
        $this->operationLog->record(
            'moderation.inspect',
            'success',
            $now,
            $account,
            $id,
            $reason,
            (string) $row['version'],
            (string) $row['access_version'],
        );

        return $this->publicationWorkflow->view($row, $locale, $available);
    }
}
