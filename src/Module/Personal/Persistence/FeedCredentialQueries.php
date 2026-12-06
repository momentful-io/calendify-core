<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Persistence;

use Calendify\Core\Api\PersonalUse\Value\FeedScope;
use Calendify\Core\Api\PersonalUse\Value\FeedSecret;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Credential SQL only; no secret plaintext is accepted, selected, stored or returned. @internal */
final readonly class FeedCredentialQueries
{
    private const FROM = (' FROM ' . Tables::FEED_CREDENTIAL . ' f JOIN ' . Tables::ACCOUNT
        . ' a ON a.id=f.account_id LEFT JOIN ' . Tables::PUBLICATION . ' p ON p.id=f.publication_id LEFT JOIN '
        . Tables::COLLECTION_RUN . ' r ON r.id=f.run_id LEFT JOIN ' . Tables::PUBLICATION
        . ' x ON x.id=f.context_collection_id LEFT JOIN ' . Tables::PUBLICATION . ' z ON z.id=r.collection_id');
    private const COLUMNS = 'f.id,f.public_uuid,f.account_id,f.security_version,f.scope_kind,f.favorites_only,f.timezone,f.locale,f.created_at,f.expires_at,f.revoked_at,a.public_uuid account_uuid,p.public_uuid publication_uuid,r.public_uuid run_uuid,x.public_uuid context_uuid,COALESCE(p.public_uuid,z.public_uuid,x.public_uuid) source_uuid,r.anchor_date';

    public function __construct(private Connection $connection) {}

    /**
     * @return array<string,mixed>|false
     */
    public function find(Identity $id, bool $lock = false, ?string $owner = null, bool $write = false): array|false
    {
        $where = null === $owner ? '' : ' AND f.account_id=?';
        $parameters = null === $owner ? [$id->bytes()] : [$id->bytes(), $owner];
        $types = null === $owner ? [ParameterType::BINARY] : [ParameterType::BINARY, ParameterType::STRING];

        return $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . ',f.token_hash' . self::FROM . ' WHERE f.public_uuid=?' . $where . ($lock
                ? ($write ? ' FOR UPDATE' : ' ' . ReaderConnection::shareLock($this->connection) . '') : ''),
            $parameters,
            $types,
        );
    }

    /** Metadata projection explicitly excludes token_hash.
     * @return list<array<string,mixed>>
     */
    public function page(string $owner, ?Identity $after, int $limit): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . self::FROM
            . ' WHERE f.account_id=? AND f.public_uuid>? ORDER BY f.public_uuid LIMIT ' . ($limit + 1) . ' '
            . ReaderConnection::shareLock($this->connection) . '',
            [$owner, $after?->bytes() ?? str_repeat("\0", 16)],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $current
     */
    public function insert(
        FeedSecret $secret,
        FeedScope $scope,
        array $current,
        ?string $publication,
        ?string $run,
        ?string $context,
        string $now,
        ?string $expires,
    ): void {
        $this->connection->insert(Tables::FEED_CREDENTIAL, [
            'public_uuid' => $secret->selector->bytes(),
            'account_id' => $current['id'],
            'security_version' => $current['security_version'],
            'scope_kind' => $scope->kind,
            'publication_id' => $publication,
            'run_id' => $run,
            'context_collection_id' => $context,
            'favorites_only' => (int) $scope->favoritesOnly,
            'timezone' => $scope->timezone,
            'locale' => $scope->locale,
            'token_hash' => $secret->digest(),
            'created_at' => $now,
            'expires_at' => $expires,
        ], ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY]);
    }

    public function revoke(string $owner, Identity $id, string $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::FEED_CREDENTIAL
            . ' SET revoked_at=COALESCE(revoked_at,?) WHERE account_id=? AND public_uuid=?',
            [$now, $owner, $id->bytes()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
    }
}
