<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Module\Accounts\Payload\EmailChangePayload;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SensitiveParameter;

/** Identity uniqueness and action SQL; no caller chooses columns, owner or scope.
 * @internal
 */
final readonly class IdentityChangeQueries
{
    public function __construct(private Connection $connection) {}

    public function usernameTaken(string $key, string $owner): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ACCOUNT . ' WHERE username_key=? AND id<>? FOR UPDATE',
            [$key, $owner],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    public function emailTaken(#[SensitiveParameter] string $key, string $owner): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ACCOUNT . ' WHERE email_key=? AND id<>? FOR UPDATE',
            [$key, $owner],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    public function rename(string $owner, string $username, string $key): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT
            . ' SET username=?,username_key=?,security_version=security_version+1,version=version+1 WHERE id=?',
            [$username, $key, $owner],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
    }

    public function email(string $owner, #[SensitiveParameter] string $email, #[SensitiveParameter] string $key): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT
            . ' SET email=?,email_key=?,security_version=security_version+1,version=version+1 WHERE id=?',
            [$email, $key, $owner],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
    }

    public function revoke(string $owner, string $now, ?string $kind = null): void
    {
        $this->connection->executeStatement(
            ('UPDATE ' . Tables::ACCOUNT_ACTION
                . ' SET revoked_at=? WHERE account_id=? AND consumed_at IS NULL AND revoked_at IS NULL') . (null
            === $kind ? '' : ' AND kind=?'),
            null === $kind ? [$now, $owner] : [$now, $owner, $kind],
        );
    }

    public function emailProof(
        string $owner,
        string $securityVersion,
        ConfirmationToken $token,
        string $expires,
        #[SensitiveParameter] string $email,
    ): void {
        $this->connection->insert(Tables::ACCOUNT_ACTION, [
            'public_uuid' => $token->selector->bytes(),
            'account_id' => $owner,
            'kind' => 'email-change',
            'token_hash' => $token->digest(),
            'expires_at' => $expires,
            'security_version' => $securityVersion,
            'payload' => (new EmailChangePayload())->encode($email),
        ], ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY]);
    }
}
