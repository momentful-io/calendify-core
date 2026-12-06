<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Account SQL. The caller owns authorization and transaction lifetime.
 * @internal
 */
final readonly class AccountStore
{
    public function __construct(private Connection $connection) {}

    /** Public profile metadata only; no username, contact, security material or JSON payload.
     * @param array{string,string}|null $window
     *
     * @return list<array<string,mixed>>
     */
    public function crawlerMetadata(?array $window, ?Identity $after): array
    {
        $parameters = [$after?->bytes() ?? str_repeat("\0", 16)];
        $types = [ParameterType::BINARY];
        $datePredicate = '';
        if (null !== $window) {
            $datePredicate = ' AND created_at>=? AND created_at<?';
            array_push($parameters, ...$window);
            array_push($types, ParameterType::STRING, ParameterType::STRING);
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT id,public_uuid,kind,state,activated_at,profile_visibility,created_at FROM ' . Tables::ACCOUNT . '
            WHERE public_uuid>? AND kind IN (\'user\',\'managed\') AND state=\'active\' AND (kind=\'managed\' OR activated_at IS NOT NULL) AND profile_visibility=\'public\'')
            . $datePredicate . ' ORDER BY public_uuid LIMIT 500 ' . ReaderConnection::shareLock($this->connection) . '',
            $parameters,
            $types,
        );
    }

    public function username(string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT username FROM ' . Tables::ACCOUNT . ' WHERE id=?', [$id]);
    }

    /** @return array<string, mixed>|false */
    public function profileMetadata(Identity $id, bool $write = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,public_uuid,kind,state,activated_at,profile_visibility,avatar_asset_id,version,public_slug FROM '
                . Tables::ACCOUNT . ' WHERE public_uuid=? ') . ($write
                ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** Resolve only current profile metadata in the fixed public address namespace.
     * @return array<string,mixed>|false
     */
    public function profileBySlug(string $slug): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,public_uuid,kind,state,activated_at,profile_visibility,avatar_asset_id,version,public_slug FROM '
                . Tables::ACCOUNT . ' WHERE public_slug=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$slug],
        );
    }

    /** @return array<string, mixed> Only after current profile audience admission. */
    public function profileText(string $id, string $visibility): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT display_name,biography,website FROM ' . Tables::ACCOUNT
                . ' WHERE id=? AND profile_visibility=? AND state=\'active\' ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$id, $visibility],
        );
    }

    public function advanceSecurityVersion(string $id): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET security_version=security_version+1, version=version+1 WHERE id=?',
            [$id],
        );
    }

    public function advanceVersion(string $id): void
    {
        $this->connection->executeStatement('UPDATE ' . Tables::ACCOUNT . ' SET version=version+1 WHERE id=?', [$id]);
    }

    /** @return array<string, mixed> The caller checks current owner admission. */
    public function settings(string $id): array
    {
        return $this->connection->fetchAssociative(
            ('SELECT version,profile_visibility,display_name,biography,website,preferences,avatar_asset_id FROM '
                . Tables::ACCOUNT . ' WHERE id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        )
            ?: throw new OperationFailed('account.unavailable');
    }

    /** @return array<string,mixed> The caller checks current owner admission; ordinary reads remain nonlocking. */
    public function display(string $id): array
    {
        return $this->connection->fetchAssociative(
            ('SELECT username,version,display_name,preferences,avatar_asset_id FROM ' . Tables::ACCOUNT
                . ' WHERE id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$id],
        )
            ?: throw new OperationFailed('account.unavailable');
    }

    /** Lock the aggregate profile without loading private settings or extension payloads.
     * @return array<string,mixed>|false
     */
    public function updateTarget(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,kind,state,activated_at,version,display_name,profile_visibility,biography,website,public_slug FROM '
            . Tables::ACCOUNT . ' WHERE public_uuid=? FOR UPDATE',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** Load private preferences only when the owner selected that field. */
    public function preferences(string $id): string
    {
        return (string) $this->connection->fetchOne(
            ('SELECT preferences FROM ' . Tables::ACCOUNT . ' WHERE id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$id],
        );
    }

    /** Return the committed-in-transaction aggregate revision after a successful update. */
    public function version(string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT version FROM ' . Tables::ACCOUNT . ' WHERE id=?', [$id]);
    }

    /** Write only selected public fields and optional private preferences in one statement.
     * @param array<string,mixed> $changes
     */
    public function applyPatch(string $id, array $changes, ?AccountPreferences $preferences): void
    {
        $columns = [
            'displayName' => 'display_name',
            'profileVisibility' => 'profile_visibility',
            'biography' => 'biography',
            'website' => 'website',
            'publicSlug' => 'public_slug',
        ];
        $sets = [];
        $parameters = [];
        $types = [];
        foreach ($changes as $field => $value) {
            $sets[] = $columns[$field] . '=?';
            $parameters[] = $value;
        }
        if (null !== $preferences) {
            $sets[] = "preferences=JSON_SET(preferences,'$.data.locale',?,'$.data.timezone',?,'$.data.theme',?,'$.data.view',?,'$.data.weekStartsOn',?,'$.data.notifications',JSON_EXTRACT(?,'$'))";
            $notifications = json_encode(
                [
                    'publication' => $preferences->publicationNotifications,
                    'reminder' => $preferences->reminderNotifications,
                    'system' => $preferences->systemNotifications,
                ],
                \JSON_THROW_ON_ERROR,
            );
            $types[count($parameters) + 4] = ParameterType::INTEGER;
            array_push(
                $parameters,
                $preferences->locale,
                $preferences->timezone,
                $preferences->theme,
                $preferences->view,
                $preferences->weekStartsOn,
                $notifications,
            );
        }
        $parameters[] = $id;
        $this->connection->executeStatement(
            ('UPDATE ' . Tables::ACCOUNT . ' SET ') . implode(',', $sets) . ',version=version+1 WHERE id=?',
            $parameters,
            $types,
        );
    }

    public function revokeRefreshTokens(string $id, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION
            . ' SET revoked_at=? WHERE account_id=? AND kind=\'refresh\' AND revoked_at IS NULL',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $id,
            ],
        );
    }
}
