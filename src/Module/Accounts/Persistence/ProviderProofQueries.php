<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SensitiveParameter;

/** Hashed current-account proof slots; kind/family lifecycle remains distinct from refresh. @internal */
final readonly class ProviderProofQueries
{
    public function __construct(private Connection $connection) {}

    /** Current display revision/password availability; listing never consumes a proof or locks its account.
     * @return array<string,mixed>|false
     */
    public function loginAccount(string $account): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,version,password_hash FROM ' . Tables::ACCOUNT . ' WHERE id=?',
            [$account],
        );
    }

    public function insert(
        string $owner,
        string $securityVersion,
        ProviderReauthenticationToken $token,
        string $expires,
        #[SensitiveParameter] string $payload,
    ): void {
        $this->connection->insert(
            Tables::ACCOUNT_ACTION,
            [
                'public_uuid' => $token->selector->bytes(),
                'account_id' => $owner,
                'kind' => 'social-proof',
                'token_hash' => $token->digest(),
                'expires_at' => $expires,
                'security_version' => $securityVersion,
                'payload' => $payload,
            ],
            ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY],
        );
    }

    /** @return array<string, mixed>|false */
    public function locked(string $owner, ProviderReauthenticationToken $token): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ACCOUNT_ACTION
            . ' WHERE account_id=? AND public_uuid=? AND token_hash=? AND kind=\'social-proof\' FOR UPDATE',
            [$owner, $token->selector->bytes(), $token->digest()],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /** Private indexed preflight locator, rechecked under the current account lock before use.
     * @return array<string, mixed>|false
     */
    public function candidate(ProviderReauthenticationToken $token): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT a.public_uuid AS account_uuid,p.security_version,p.payload FROM ' . Tables::ACCOUNT_ACTION
            . ' p JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=p.account_id WHERE p.public_uuid=? AND p.token_hash=? AND p.kind=\'social-proof\'',
            [$token->selector->bytes(), $token->digest()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /** @return array<string, mixed>|false */
    public function ownedLink(string $owner, Identity $link): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT public_uuid,provider_key,subject FROM ' . Tables::SOCIAL_IDENTITY
            . ' WHERE account_id=? AND public_uuid=? FOR UPDATE',
            [$owner, $link->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @return list<array<string, mixed>> */
    public function methods(string $owner): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT public_uuid,provider_key FROM ' . Tables::SOCIAL_IDENTITY
            . ' WHERE account_id=? ORDER BY public_uuid LIMIT 1001',
            [$owner],
        );
        if (\count($rows) > 1000) {
            throw new OperationFailed('account.login_methods_limit');
        }

        return $rows;
    }

    public function rotate(
        string $action,
        ProviderReauthenticationToken $token,
        string $expires,
        #[SensitiveParameter] string $payload,
    ): void {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION . ' SET public_uuid=?,token_hash=?,expires_at=?,payload=? WHERE id=?',
            [$token->selector->bytes(), $token->digest(), $expires, $payload, $action],
            [
                ParameterType::BINARY,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
            ],
        );
    }

    public function currentLink(string $owner, Identity $link, string $provider): mixed
    {
        return $this->connection->fetchOne(
            'SELECT subject FROM ' . Tables::SOCIAL_IDENTITY
            . ' WHERE account_id=? AND public_uuid=? AND provider_key=? FOR UPDATE',
            [$owner, $link->bytes(), $provider],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
    }

    public function consume(string $action, string $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION . ' SET consumed_at=? WHERE id=?',
            [$now, $action],
        );
    }
}
