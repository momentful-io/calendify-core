<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Log;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Host\AuditCorrelationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\ClientGrant;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/** Redacted operation metadata. SQL transactions defer success events until commit;
 * file failures are reported to the operator and never retry a domain operation.
 *
 * @internal
 * Redacted commit logging accepts the existing principal types and records only their safe identities
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class OperationLog
{
    /** @var list<array{logger:LoggerInterface,level:string,event:string,context:array<string,mixed>}>|null */
    private ?array $pending = null;
    private readonly LoggerInterface $logger;
    private readonly int $retentionDays;

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $operationLogger,
        private readonly RetentionPolicy $retentionPolicy,
        ?int $retentionDays = null,
    ) {
        $this->logger = $this->operationLogger;
        $this->retentionDays = $retentionDays ?? $this->retentionPolicy->auditDays;
        if ($this->retentionDays < 0 || $this->retentionDays > 3650) {
            throw new InvalidInput('log.invalid_retention');
        }
    }

    public function begin(): void
    {
        $this->pending = [];
    }

    public function committed(): void
    {
        $events = $this->pending ?? [];
        $this->rolledBack();
        foreach ($events as $entry) {
            self::emit($entry);
        }
    }

    public function rolledBack(): void
    {
        $this->pending = null;
    }

    /** @param array{logger:LoggerInterface,level:string,event:string,context:array<string,mixed>} $entry */
    private static function emit(array $entry): void
    {
        try {
            $entry['logger']->log($entry['level'], $entry['event'], $entry['context']);
        } catch (Throwable) {
            error_log('calendify.operation_log_write_failed');
            if ('moderation.inspect' === $entry['event']) {
                throw new EnvironmentFailure('moderation.inspection_log_unavailable');
            }
        }
    }

    public function denied(string $action, ?AccountAuthority $actor, ?Identity $resource = null): void
    {
        $this->record(
            'authorization.denied',
            'denied',
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $actor,
            $resource,
            reason: $action,
        );
    }

    public function record(
        string $action,
        string $result,
        DateTimeImmutable $now,
        AccountAuthority|ClientGrant|Identity|null $actor = null,
        ?Identity $resource = null,
        #[SensitiveParameter] ?string $reason = null,
        ?string $resourceVersion = null,
        ?string $accessVersion = null,
    ): void {
        if (!preg_match('/\A[a-z][a-z0-9_.]{0,95}\z/D', $action)
            || !preg_match(
                '/\A[a-z][a-z0-9_.]{0,47}\z/D',
                $result,
            )) {
            throw new InvalidInput('log.invalid_code');
        }
        if (0 === $this->retentionDays) {
            return;
        }
        $context = [
            'id' => (string) Identity::create(),
            'action' => $action,
            'result' => $result,
            'occurredAt' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'resource' => null === $resource ? null : (string) $resource,
            'correlation' => $this->connection instanceof AuditCorrelationInterface
                ? $this->connection->auditCorrelation() : null,
            'resourceVersion' => $resourceVersion,
            'accessVersion' => $accessVersion,
        ] + $this->actorContext($actor) + $this->reasonContext($action, $reason);
        $entry = [
            'logger' => $this->logger,
            'level' => 'success' === $result ? 'info' : 'notice',
            'event' => $action,
            'context' => $context,
        ];
        if (null !== $this->pending) {
            $this->pending[] = $entry;
        } else {
            self::emit($entry);
        }
    }

    /** @return array{actor:?string,credential:?string} */
    private function actorContext(AccountAuthority|ClientGrant|Identity|null $actor): array
    {
        $credential = $actor instanceof ClientGrant
            ? $actor->credential
            : ($actor instanceof AccountAuthority ? $actor->client?->credential : null);
        $uuid = $actor instanceof AccountAuthority ? $actor->uuid : ($actor instanceof Identity ? $actor : null);

        return [
            'actor' => null === $uuid ? null : (string) $uuid,
            'credential' => null === $credential ? null : (string) $credential,
        ];
    }

    /** @return array<string,string> */
    private function reasonContext(string $action, ?string $reason): array
    {
        // Required administrator moderation reasons stay in privileged operator logs only.
        if (null !== $reason
            && \in_array(
                $action,
                [
                    'moderation.hold',
                    'moderation.release',
                    'moderation.inspect',
                    'discovery.enable',
                    'discovery.disable',
                    'account.status',
                ],
                true,
            )) {
            return ['moderationReason' => $reason];
        } elseif (null !== $reason && preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/D', $reason)) {
            return ['reasonCode' => $reason];
        }

        return [];
    }

    public function authenticationDenied(): void
    {
        $this->record('authentication.rejected', 'invalid', new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /** @param list<array<string,mixed>> $publications */
    public function inheritedPublications(array $publications, DateTimeImmutable $now, AccountAuthority $actor): void
    {
        foreach ($publications as $publication) {
            $this->record(
                'publication.visibility_inherited',
                'success',
                $now,
                $actor,
                Identity::fromBytes($publication['public_uuid']),
                resourceVersion: (string) $publication['version'],
                accessVersion: (string) $publication['access_version'],
            );
        }
    }
}
