<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SensitiveParameter;

/** Password-action SQL; account-before-action locking and policy belong to the Core workflow.
 * @internal
 */
final readonly class RecoveryQueries
{
    public function __construct(private Connection $connection) {}

    /** @return array<string, mixed>|false */
    public function byEmail(#[SensitiveParameter] string $key): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT . ' WHERE email_key=? FOR UPDATE',
            [$key],
            [ParameterType::BINARY],
        );
    }

    public function insertReset(
        string $account,
        string $securityVersion,
        ConfirmationToken $token,
        string $expires,
    ): void {
        $this->connection->insert(Tables::ACCOUNT_ACTION, [
            'public_uuid' => $token->selector->bytes(),
            'account_id' => $account,
            'kind' => 'reset',
            'token_hash' => $token->digest(),
            'expires_at' => $expires,
            'security_version' => $securityVersion,
            'payload' => '{"schema":"urn:calendify:payload:action-reset:1","data":{}}',
        ], ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY]);
    }

    public function replacePassword(string $account, #[SensitiveParameter] string $hash, string $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT
            . ' SET password_hash=?,security_version=security_version+1,version=version+1 WHERE id=?',
            [$hash, $account],
        );
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION
            . ' SET revoked_at=? WHERE account_id=? AND consumed_at IS NULL AND revoked_at IS NULL',
            [$now, $account],
        );
    }
}
