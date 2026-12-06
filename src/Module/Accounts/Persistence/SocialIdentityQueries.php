<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Stable namespace/subject only; never match email, display name or handler/client-service name. @internal */
final readonly class SocialIdentityQueries
{
    public function __construct(private Connection $connection) {}

    /** @return array<string, mixed>|false */
    public function candidate(ProviderIdentity $identity): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT a.id,a.public_uuid,a.kind,a.state,a.activated_at,a.security_version,s.public_uuid AS social_uuid FROM '
            . Tables::SOCIAL_IDENTITY . ' s JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=s.account_id WHERE s.provider_key=? AND s.subject=?',
            [$identity->provider, $identity->subject()],
        );
    }

    public function currentLink(ProviderIdentity $identity, string $account): mixed
    {
        return $this->connection->fetchOne(
            'SELECT public_uuid FROM ' . Tables::SOCIAL_IDENTITY
            . ' WHERE account_id=? AND provider_key=? AND subject=? FOR UPDATE',
            [$account, $identity->provider, $identity->subject()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }

    public function insert(Identity $link, string $account, ProviderIdentity $identity): void
    {
        $this->connection->insert(Tables::SOCIAL_IDENTITY, [
            'public_uuid' => $link->bytes(),
            'account_id' => $account,
            'provider_key' => $identity->provider,
            'subject' => $identity->subject(),
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    /** @return array<string,mixed>|false */
    public function identity(ProviderIdentity $identity): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT public_uuid,account_id FROM ' . Tables::SOCIAL_IDENTITY
            . ' WHERE provider_key=? AND subject=? FOR UPDATE',
            [$identity->provider, $identity->subject()],
        );
    }

    public function remove(string $account, Identity $link): void
    {
        $this->connection->executeStatement(
            'DELETE FROM ' . Tables::SOCIAL_IDENTITY . ' WHERE account_id=? AND public_uuid=?',
            [$account, $link->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    public function changed(string $account): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET version=version+1,security_version=security_version+1 WHERE id=?',
            [$account],
        );
    }
}
