<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\Participant;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Bounded ordered assignments; caller owns current publication authorization and transaction. @internal */
final readonly class ContentPersonQueries
{
    public function __construct(
        private Connection $connection,
        private PersonQueries $personQueries,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    /** Assignment keys only, including duplicate roles; Core admits metadata before loading titles.
     * The keyset skips all roles of an already visited entry. Shared locks retain current uses.
     *
     * @return list<string> Binary public entry UUIDs, at most 100 assignment rows
     */
    public function forPerson(string $person, string $publisher, ?Identity $after): array
    {
        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                ('SELECT p.public_uuid
            FROM ' . Tables::CONTENT_PERSON . ' assigned JOIN ' . Tables::PUBLICATION . ' p ON p.id=assigned.content_id
            WHERE assigned.person_id=? AND p.publisher_id=? AND p.public_uuid>?
            ORDER BY p.public_uuid LIMIT 100 ') . ReaderConnection::shareLock($this->connection) . '',
                [$person, $publisher, $after?->bytes() ?? str_repeat("\0", 16)],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
            ),
        );
    }

    /** @return list<Participant> */
    public function forContent(string $content, ?string $accessVersion = null): array
    {
        if (null === $accessVersion && !$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT t.*,p.public_uuid publisher_uuid,c.role_key,c.position,cp.publisher_id content_publisher_id
            FROM ' . Tables::CONTENT_PERSON . ' c JOIN ' . Tables::PERSON . ' t ON t.id=c.person_id JOIN '
                . Tables::ACCOUNT . ' p ON p.id=t.publisher_id
            JOIN ' . Tables::PUBLICATION
                . ' cp ON cp.id=c.content_id WHERE c.content_id=? AND (? IS NULL OR cp.access_version=?) ORDER BY c.position,t.public_uuid,c.role_key LIMIT 101 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$content, $accessVersion, $accessVersion],
        );
        if (\count($rows) > 100) {
            throw new OperationFailed(
                'person.invalid_structure',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $queries = $this->personQueries;
        $items = [];
        foreach ($rows as $row) {
            if ((string) $row['publisher_id'] !== (string) $row['content_publisher_id']
                || (int) $row['position'] !== \count($items)
                || !preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', (string) $row['role_key'])) {
                throw new OperationFailed(
                    'person.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $items[] = new Participant($queries->fromRow($row), (string) $row['role_key'], (int) $row['position']);
        }

        return $items;
    }

    /** @param list<array{person_id:string,role_key:string,position:int}> $entries */
    public function replace(string $content, array $entries, bool $creating = false): void
    {
        if ($this->masterReferenceQueries->hasIncoming(Tables::CONTENT_PERSON)) {
            throw new OperationFailed('person.assignment_references_require_resolution');
        }
        if (!$creating) {
            $this->connection->delete(Tables::CONTENT_PERSON, ['content_id' => $content]);
        }
        foreach ($entries as $entry) {
            $this->connection->insert(Tables::CONTENT_PERSON, ['content_id' => $content] + $entry);
        }
    }
}
