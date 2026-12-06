<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Current sole-custody/reference metadata only; never foreign titles, bodies or personal marks.
 * @internal
 */
final readonly class ErasurePublicationQueries
{
    public function __construct(private Connection $connection) {}

    /** Scalar identity existence only; the caller independently proves current genuine custody. */
    public function exists(Identity $id): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::PUBLICATION . ' WHERE public_uuid=? FOR UPDATE',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** Publisher-space custody plus no independent other resource owner.
     * @return list<array<string,mixed>>
     */
    public function eligible(Identity $subject): array
    {
        return $this->connection->fetchAllAssociative(
            $this->eligibility() . ' ORDER BY p.public_uuid FOR UPDATE',
            [$subject->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function eligibility(): string
    {
        return 'SELECT p.id,p.public_uuid,p.publisher_id FROM ' . Tables::PUBLICATION . ' p
            JOIN ' . Tables::OWNERSHIP_SCOPE . ' parent ON parent.publisher_id=p.publisher_id AND parent.resolved=1
            JOIN ' . Tables::OWNERSHIP_MEMBER . ' mine ON mine.scope_id=parent.id
            JOIN ' . Tables::ACCOUNT . ' a ON a.id=mine.account_id AND a.public_uuid=?
            JOIN ' . Tables::OWNERSHIP_SCOPE . ' own ON own.publication_id=p.id AND own.resolved=1
            WHERE NOT EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_MEMBER . ' other WHERE other.scope_id=parent.id AND other.account_id<>a.id)
            AND NOT EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_MEMBER
            . ' other WHERE other.scope_id=own.id AND other.account_id<>a.id)';
    }

    /** @param list<string> $targets
     * @return array{list<string>,list<string>}
     */
    public function related(array $targets): array
    {
        $slots = implode(',', array_fill(0, \count($targets), '?'));
        $parents = $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT collection_id FROM ' . Tables::COLLECTION_ITEM . '
            WHERE child_id IN (') . $slots . ') AND collection_id NOT IN (' . $slots
            . ') ORDER BY collection_id FOR UPDATE',
            [...$targets, ...$targets],
        );
        $main = $this->connection->fetchFirstColumn(
            ('SELECT id FROM ' . Tables::PUBLICATION . ' WHERE main_collection_id IN (') . $slots . ')
            AND id NOT IN (' . $slots . ') ORDER BY id FOR UPDATE',
            [...$targets, ...$targets],
        );

        return [array_map(strval(...), $parents), array_map(strval(...), $main)];
    }

    /** Lock identities only, in the same deterministic order as the existing deletion workflow.
     * @param list<string> $accounts
     */
    public function lockRecipients(array $accounts): void
    {
        foreach (array_chunk($accounts, 500) as $chunk) {
            $this->connection->fetchFirstColumn(
                'SELECT id FROM ' . Tables::ACCOUNT . ' WHERE id IN (?) ORDER BY id FOR UPDATE',
                [$chunk],
                [ArrayParameterType::STRING],
            );
        }
    }
}
