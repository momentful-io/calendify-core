<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access\Persistence;

use Calendify\Core\Api\IdentityAccess\Dto\SessionAuthentication;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\RefreshToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Existing action rows retain consumed digests through the family's absolute expiry for replay detection.
 * @internal
 */
final readonly class SessionRows
{
    public function __construct(private Connection $connection, private string $purpose = 'native') {}

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            (string) $this->connection->fetchOne('SELECT UTC_TIMESTAMP(6)'),
            new DateTimeZone('UTC'),
        );
    }

    /** @return array{account: array<string, mixed>, action: array<string, mixed>}|null */
    public function lock(RefreshToken $token): ?array
    {
        $id = $this->connection->fetchOne(
            'SELECT account_id FROM ' . Tables::ACCOUNT_ACTION . ' WHERE public_uuid=?',
            [$token->selector->bytes()],
            [ParameterType::BINARY],
        );
        if (false === $id) {
            hash_equals(str_repeat("\0", 32), $token->digest($this->purpose));

            return null;
        }
        // All issuance/rotation/revocation and protected operations lock account before actions.
        $account = $this->connection->fetchAssociative(
            'SELECT id,public_uuid,kind,state,activated_at,security_version FROM ' . Tables::ACCOUNT
            . ' WHERE id=? FOR UPDATE',
            [$id],
        );
        $action = $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT_ACTION . ' WHERE public_uuid=? AND account_id=? FOR UPDATE',
            [$token->selector->bytes(), $id],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        if (false === $account || false === $action || 'refresh' !== $action['kind']
            || !hash_equals(
                (string) $action['token_hash'],
                $token->digest($this->purpose),
            )) {
            return null;
        }

        return ['account' => $account, 'action' => $action];
    }

    public function insert(
        string $account,
        AuthenticatedAccount $actor,
        Identity $family,
        DateTimeImmutable $expires,
    ): SessionAuthentication {
        $token = RefreshToken::issue();
        $this->connection->insert(
            Tables::ACCOUNT_ACTION,
            [
                'public_uuid' => $token->selector->bytes(),
                'account_id' => $account,
                'kind' => 'refresh',
                'family_id' => $family->bytes(),
                'token_hash' => $token->digest($this->purpose),
                'expires_at' => $expires->format('Y-m-d H:i:s.u'),
                'security_version' => $actor->securityVersion,
                'payload' => '{"schema":"urn:calendify:payload:action-refresh:1","data":{}}',
            ],
            [
                'public_uuid' => ParameterType::BINARY,
                'family_id' => ParameterType::BINARY,
                'token_hash' => ParameterType::BINARY,
            ],
        );

        return new SessionAuthentication(
            new AuthenticatedAccount($actor->id, $actor->securityVersion, sessionFamily: $family), $token, $expires,
        );
    }

    public function revoke(string $account, Identity $family, DateTimeImmutable $now): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION
            . ' SET revoked_at=? WHERE account_id=? AND family_id=? AND kind=\'refresh\' AND revoked_at IS NULL',
            [$now->format('Y-m-d H:i:s.u'), $account, $family->bytes()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
    }
}
