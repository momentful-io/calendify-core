<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Persistence;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentQueries;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class ImportPublicationQueries
{
    public function __construct(private Connection $connection, private SearchDocumentQueries $searchDocumentQueries) {}

    public function mappedPublication(Identity $id): mixed
    {
        return $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::PUBLICATION . ' WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function lockCreatedIdentity(Identity $id): mixed
    {
        return $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::PUBLICATION . ' WHERE public_uuid=? FOR UPDATE',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $source
     */
    public function collectionCount(array $source): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::PUBLICATION . ' WHERE publisher_id=? AND kind=\'collection\' ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$source['publisher_id']],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function managedPayload(string $kind, array $row): mixed
    {
        return $this->connection->fetchOne(
            'SELECT ' . ('content' === $kind ? 'attributes' : 'settings') . ' FROM ' . Tables::authoredDetail($kind)
            . ' WHERE id=? FOR UPDATE',
            [$row['id']],
        );
    }

    /**
     * @param array<string,mixed> $details
     * @param array<string,mixed> $row
     */
    public function replaceTypedPayload(string $kind, PublicationDraft $draft, array $details, array $row): int|string
    {
        return $this->connection->update(
            Tables::authoredDetail($kind),
            ['content' === $kind ? 'attributes' : 'settings' => $draft->payload] + $details,
            ['id' => $row['id']],
        );
    }

    /**
     * @param array<string,mixed> $where
     */
    public function existingTextLocale(array $where): mixed
    {
        return $this->connection->fetchOne(
            'SELECT locale FROM ' . Tables::PUBLICATION_TEXT . ' WHERE publication_id=? AND locale=? FOR UPDATE',
            array_values($where),
        );
    }

    /**
     * @param array<string,mixed> $where
     * @param array<string,mixed> $text
     */
    public function insertText(array $where, array $text): int|string
    {
        return $this->connection->insert(Tables::PUBLICATION_TEXT, $where + $text);
    }

    /**
     * @param array<string,mixed> $text
     * @param array<string,mixed> $where
     */
    public function replaceText(array $text, array $where): int|string
    {
        return $this->connection->update(Tables::PUBLICATION_TEXT, $text, $where);
    }

    /**
     * @param array<string,mixed> $row
     */
    public function replacePublicationFields(
        PublicationDraft $draft,
        bool $accessChanged,
        DateTimeImmutable $now,
        array $row,
    ): int|string {
        $result = $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION
            . ' SET default_locale=?,slug=?,visibility=?,state=?,version=version+1,access_version=access_version+?,updated_at=? WHERE id=?',
            [
                $draft->locale,
                $draft->slug,
                $draft->visibility,
                $draft->state,
                (int) $accessChanged,
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $row['id'],
            ],
        );
        $this->searchDocumentQueries->refresh((string) $row['id']);

        return $result;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function managedTimeRules(string $content): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id,content_id,provider_key,temporal_digest,parameters,rrule,read_supported FROM '
            . Tables::TIME_RULE . ' WHERE content_id=? ORDER BY id LIMIT 2 FOR UPDATE',
            [$content],
        );
    }

    /**
     * @param list<array<string,mixed>> $rules
     */
    public function managedOverrides(array $rules): mixed
    {
        return $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::OCCURRENCE_OVERRIDE . ' WHERE rule_id=? LIMIT 1 FOR UPDATE',
            [$rules[0]['id']],
        );
    }

    public function versionOf(string $internal): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT version FROM ' . Tables::PUBLICATION . ' WHERE id=?',
            [$internal],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function oldParentUuid(array $row): mixed
    {
        return $this->connection->fetchOne(
            'SELECT public_uuid FROM ' . Tables::PUBLICATION . ' WHERE id=?',
            [$row['collection_id']],
        );
    }
}
