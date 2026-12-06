<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Accounts\Authentication\AccountKeys;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SensitiveParameter;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 * Account lifecycle SQL includes the native-index partition fence before insert/delete. Keeping that fence at the data mutation prevents unfenced alternative callers.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class AccountQueries
{
    public function __construct(private Connection $connection, private RoleRules $roleRules) {}

    /** @return list<array<string, mixed>> */
    public function reservationConflicts(
        string $usernameKey,
        #[SensitiveParameter]
        string $emailKey,
    ): array {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT . ' WHERE username_key=? OR email_key=? ORDER BY id FOR UPDATE',
            [$usernameKey, $emailKey],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    public function hasRetainedState(string $account): bool
    {
        // Account ownership and reference set. Account-bearing migrations must extend it.
        $queries = [
            'SELECT account_id FROM ' . Tables::OWNERSHIP_MEMBER . ' WHERE account_id=?',
            'SELECT proposer_id FROM ' . Tables::OWNERSHIP_OFFER . ' WHERE proposer_id=? OR recipient_id=?',
            'SELECT uploaded_by FROM ' . Tables::MEDIA_ASSET . ' WHERE uploaded_by=?',
            'SELECT id FROM ' . Tables::ACCOUNT . ' WHERE id=? AND avatar_asset_id IS NOT NULL',
            'SELECT account_id FROM ' . Tables::SOCIAL_IDENTITY . ' WHERE account_id=?',
            'SELECT account_id FROM ' . Tables::ROLE_ASSIGNMENT . ' WHERE account_id=?',
            'SELECT account_id FROM ' . Tables::PROVIDER_REQUEST . ' WHERE account_id=? OR reviewed_by=?',
            'SELECT created_by FROM ' . Tables::ACCOUNT . ' WHERE created_by=?',
            'SELECT created_by FROM ' . Tables::COLLECTION_RUN . ' WHERE created_by=?',
            'SELECT account_id FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' WHERE account_id=?',
            'SELECT account_id FROM ' . Tables::PERSONAL_SELECTION . ' WHERE account_id=?',
            'SELECT account_id FROM ' . Tables::API_CLIENT_CREDENTIAL . ' WHERE account_id=?',
            'SELECT account_id FROM ' . Tables::ACCOUNT_ACTION
            . ' WHERE account_id=? AND (kind<>\'confirm\' OR consumed_at IS NOT NULL)',
        ];
        foreach ($queries as $query) {
            $parameters = array_fill(0, substr_count($query, '?'), $account);
            if (false !== $this->connection->fetchOne($query . ' LIMIT 1', $parameters)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,mixed>|false Current identity is locked before eligibility/token changes. */
    public function reservationByEmail(
        #[SensitiveParameter]
        string $emailKey,
    ): array|false {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT . ' WHERE email_key=? FOR UPDATE',
            [$emailKey],
            [ParameterType::BINARY],
        );
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function loginCandidates(string $username, ?string $email): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT . ' WHERE username_key=? OR email_key=? LIMIT 2',
            [$username, $email],
            [ParameterType::BINARY, null === $email ? ParameterType::NULL : ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $candidate
     *
     * @return array<string,mixed>|false
     */
    public function lockLoginAccount(array $candidate): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT . ' WHERE id=? FOR UPDATE',
            [$candidate['id']],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function replacePasswordHash(?string $replacementHash, array $row): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET password_hash=?, version=version+1 WHERE id=?',
            [$replacementHash, $row['id']],
        );
    }

    public function confirmationAccountId(ConfirmationToken $token): mixed
    {
        return $this->connection->fetchOne(
            'SELECT account_id FROM ' . Tables::ACCOUNT_ACTION . ' WHERE public_uuid=?',
            [$token->selector->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockConfirmationAccount(mixed $accountId): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT . ' WHERE id=? FOR UPDATE',
            [$accountId],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockConfirmationAction(ConfirmationToken $token, mixed $accountId): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT_ACTION . ' WHERE public_uuid=? AND account_id=? FOR UPDATE',
            [$token->selector->bytes(), $accountId],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    public function activateConfirmedAccount(string $now, mixed $accountId): int|string
    {
        $changed = $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT
            . ' SET state=\'active\', activated_at=?, pending_until=NULL, reservation_eligible=FALSE, security_version=security_version+1, version=version+1 WHERE id=?',
            [$now, $accountId],
        );
        $this->createHumanOwnership((string) $accountId);

        return $changed;
    }

    /** Record intrinsic human account custody at activation, without granting publishing permissions. */
    private function createHumanOwnership(string $account): void
    {
        $this->connection->insert(Tables::OWNERSHIP_SCOPE, ['publisher_id' => $account, 'resolved' => 1]);
        $scope = $this->connection->lastInsertId();
        $this->connection->insert(Tables::OWNERSHIP_MEMBER, ['scope_id' => $scope, 'account_id' => $account]);
    }

    /**
     * @param array<string,mixed> $action
     */
    public function consumeConfirmationAction(string $now, array $action): int|string
    {
        return $this->connection->update(Tables::ACCOUNT_ACTION, ['consumed_at' => $now], ['id' => $action['id']]);
    }

    public function revokeOtherConfirmations(string $now, mixed $accountId): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION
            . ' SET revoked_at=? WHERE account_id=? AND kind=\'confirm\' AND consumed_at IS NULL AND revoked_at IS NULL',
            [$now, $accountId],
        );
    }

    public function confirmedAccountVersion(mixed $accountId): mixed
    {
        return $this->connection->fetchOne('SELECT version FROM ' . Tables::ACCOUNT . ' WHERE id=?', [$accountId]);
    }

    /**
     * @param array<string,mixed> $account
     */
    public function removeExpiredReservation(array $account): int|string
    {
        return $this->connection->delete(Tables::ACCOUNT, ['id' => (string) $account['id']]);
    }

    /**
     * @param array{username:string,email:string} $keys
     */
    public function insertPendingAccount(
        Identity $identity,
        RegistrationInput $input,
        array $keys,
        string $passwordHash,
        string $expires,
        DateTimeImmutable $now,
    ): int|string {
        return $this->connection->insert(
            Tables::ACCOUNT,
            [
                'public_uuid' => $identity->bytes(),
                'reservation_eligible' => true,
                'username' => $input->username,
                'username_key' => $keys['username'],
                'email' => $input->email,
                'email_key' => $keys['email'],
                'password_hash' => $passwordHash,
                'state' => 'pending',
                'pending_until' => $expires,
                'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
                'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
                'created_at' => $now->format('Y-m-d H:i:s.u'),
            ],
            [
                'public_uuid' => ParameterType::BINARY,
                'username_key' => ParameterType::BINARY,
                'email_key' => ParameterType::BINARY,
                'reservation_eligible' => ParameterType::BOOLEAN,
            ],
        );
    }

    public function revokePendingConfirmations(DateTimeImmutable $now, string $account): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION
            . ' SET revoked_at=? WHERE account_id=? AND kind=\'confirm\' AND revoked_at IS NULL',
            [$now->format('Y-m-d H:i:s.u'), $account],
        );
    }

    public function verifiedContactTaken(
        #[SensitiveParameter]
        string $emailKey,
    ): bool {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ACCOUNT . ' WHERE email_key=? FOR UPDATE',
            [$emailKey],
            [ParameterType::BINARY],
        );
    }

    /** Social authentication activates identity directly; only positively evidenced contact is retained. */
    public function insertActiveSocialAccount(
        Identity $identity,
        string $username,
        string $usernameKey,
        #[SensitiveParameter]
        ?string $email,
        #[SensitiveParameter]
        ?string $emailKey,
        DateTimeImmutable $now,
    ): string {
        $this->connection->insert(
            Tables::ACCOUNT,
            [
                'public_uuid' => $identity->bytes(),
                'kind' => 'user',
                'state' => 'active',
                'reservation_eligible' => false,
                'username' => $username,
                'username_key' => $usernameKey,
                'email' => $email,
                'email_key' => $emailKey,
                'password_hash' => null,
                'pending_until' => null,
                'activated_at' => $now->format('Y-m-d H:i:s.u'),
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
                'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
            ],
            [
                'public_uuid' => ParameterType::BINARY,
                'username_key' => ParameterType::BINARY,
                'email_key' => null === $emailKey ? ParameterType::NULL : ParameterType::BINARY,
                'reservation_eligible' => ParameterType::BOOLEAN,
            ],
        );
        $internal = (string) $this->connection->lastInsertId();
        $this->createHumanOwnership($internal);

        return $internal;
    }

    public function insertConfirmationAction(
        ConfirmationToken $token,
        string $account,
        string $expires,
        string $securityVersion,
    ): int|string {
        return $this->connection->insert(
            Tables::ACCOUNT_ACTION,
            [
                'public_uuid' => $token->selector->bytes(),
                'account_id' => $account,
                'kind' => 'confirm',
                'token_hash' => $token->digest(),
                'expires_at' => $expires,
                'security_version' => $securityVersion,
                'payload' => '{"schema":"urn:calendify:payload:action-confirm:1","data":{}}',
            ],
            ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY],
        );
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function registrationDefaultRoles(): array
    {
        $keys = $this->roleRules->defaultRoles();
        if ([] === $keys) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT id,public_uuid,role_key FROM ' . Tables::ROLE
                . ' WHERE CAST(role_key AS BINARY) IN (?) ORDER BY public_uuid ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$keys],
            [ArrayParameterType::STRING],
        );
        if (count($rows) !== count($keys)) {
            throw new OperationFailed('registration.configured_role_not_installed');
        }

        return $rows;
    }

    /**
     * @param array<string,mixed> $role
     */
    public function existingGlobalRole(string $account, array $role): mixed
    {
        return $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ROLE_ASSIGNMENT
            . ' WHERE account_id=? AND role_id=? AND scope_key=\'global\' FOR UPDATE',
            [$account, $role['id']],
        );
    }

    /**
     * @param array<string,mixed> $role
     */
    public function insertDefaultRole(Identity $id, string $account, array $role): int|string
    {
        return $this->connection->insert(
            Tables::ROLE_ASSIGNMENT,
            [
                'public_uuid' => $id->bytes(),
                'account_id' => $account,
                'role_id' => $role['id'],
                'scope_key' => 'global',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    public function insertServiceAccount(Identity $id, string $username, DateTimeImmutable $now): int|string
    {
        return $this->connection->insert(
            Tables::ACCOUNT,
            [
                'public_uuid' => $id->bytes(),
                'kind' => 'integration',
                'username' => $username,
                'display_name' => $username,
                'username_key' => (new AccountKeys())->username($username),
                'email' => null,
                'email_key' => null,
                'password_hash' => null,
                'state' => 'active',
                'activated_at' => $now->format('Y-m-d H:i:s.u'),
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
                'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
            ],
            ['public_uuid' => ParameterType::BINARY, 'username_key' => ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $action
     */
    public function consumeRefreshAction(DateTimeImmutable $now, array $action): int|string
    {
        return $this->connection->update(
            Tables::ACCOUNT_ACTION,
            ['consumed_at' => $now->format('Y-m-d H:i:s.u')],
            ['id' => $action['id']],
        );
    }
}
