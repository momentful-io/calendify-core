<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;

/** Shared current pending/ready slot guard; caller owns the account transaction. @internal */
final readonly class ProviderProofGuard
{
    public function __construct(private Connection $connection, private ProviderProofQueries $providerProofQueries) {}

    /** @param array<string, mixed> $account */
    public function consume(
        AuthenticatedAccount $actor,
        array $account,
        ProviderReauthenticationToken $token,
        SensitiveAccountAction $purpose,
        DateTimeImmutable $now,
    ): void {
        $slot = $this->locked($actor, $account, $token, $purpose, $now, true);
        $this->providerProofQueries->consume(
            (string) $slot['action']['id'],
            $now
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        );
    }

    /** @param array<string, mixed> $account
     * @return array{action: array<string, mixed>, binding: ProviderProofBinding}
     */
    public function locked(
        AuthenticatedAccount $actor,
        array $account,
        ProviderReauthenticationToken $token,
        SensitiveAccountAction $purpose,
        DateTimeImmutable $now,
        bool $ready,
    ): array {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('transaction.outer_required');
        }
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $store = $this->providerProofQueries;
        $action = $store->locked((string) $account['id'], $token);
        if (!$this->live($action, $actor, $now)) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $binding = ProviderProofPayload::decode((string) $action['payload']);
        if ($binding->ready !== $ready || $binding->purpose !== $purpose
            || $binding->family?->bytes() !== $actor->sessionFamily?->bytes()
            || $binding->accountVersion !== (string) $account['version']) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $subject = $store->currentLink((string) $account['id'], $binding->link, $binding->provider);
        if (!\is_string($subject)
            || !hash_equals(
                $binding->subjectHash,
                hash('sha256', $binding->provider . "\0" . $subject),
            )) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return ['action' => $action, 'binding' => $binding];
    }

    /** @param array<string, mixed>|false $action
     * @phpstan-assert-if-true array<string, mixed> $action
     */
    private function live(array|false $action, AuthenticatedAccount $actor, DateTimeImmutable $now): bool
    {
        return false !== $action && null === $action['consumed_at'] && null === $action['revoked_at']
            && (string) $action['security_version'] === $actor->securityVersion
            && $action['expires_at'] > $now->format('Y-m-d H:i:s.u');
    }
}
