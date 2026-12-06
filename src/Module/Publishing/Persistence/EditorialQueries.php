<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** One read operation's role facts; no grant facts survive in sessions or shared caches.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class EditorialQueries
{
    /** @var list<array<string, mixed>> */
    private array $grants;

    public function __construct(
        private Connection $connection,
        private TypeRegistry $types,
        AccountAuthority $account,
        private RoleRules $roleRules,
    ) {
        $rows = $connection->fetchAllAssociative(
            ('SELECT a.scope_key,a.publisher_id,a.publication_id,r.role_key FROM ' . Tables::ROLE_ASSIGNMENT . ' a
            JOIN ' . Tables::ROLE . ' r ON r.id=a.role_id WHERE a.account_id=? ORDER BY a.id LIMIT 50001 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$account->id],
        );
        if (\count($rows) > 50000) {
            throw new OperationFailed('editorial.scope_too_large');
        }
        $grants = [];
        foreach ($rows as $row) {
            foreach ($this->roleRules->permissions((string) $row['role_key']) as $action) {
                $grants[] = $row + ['action_key' => $action];
            }
        }
        $this->grants = $grants;
    }

    /** @return list<array<string, mixed>> */
    public function publishers(?Identity $after, int $limit): array
    {
        [$editable, $values] = $this->publisherScope();
        $types = array_map(
            static fn(mixed $value) => \is_array($value) ? ArrayParameterType::STRING : ParameterType::STRING,
            $values,
        );
        $cursor = '';
        if (null !== $after) {
            $cursor = ' AND owner.public_uuid>?';
            $values[] = $after->bytes();
            $types[] = ParameterType::BINARY;
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT owner.id,owner.public_uuid,owner.version,owner.profile_visibility visibility FROM '
                . Tables::ACCOUNT . ' owner
            WHERE ') . PublisherQueries::eligible('owner') . ' AND (' . $editable . ')' . $cursor
            . ' ORDER BY owner.public_uuid LIMIT ' . ($limit + 1) . ' ' . ReaderConnection::shareLock($this->connection)
            . '',
            $values,
            $types,
        );
    }

    /** @return array{string, list<mixed>} */
    private function publisherScope(): array
    {
        [$manage, $values] = $this->scope(CoreAction::PublisherManage->value, 'owner.id');
        $conditions = [$manage];
        foreach ($this->types->definitions() as $type) {
            [$create, $parameters] = $this->scope($type->createAction, 'owner.id');
            $conditions[] = $create;
            $values = [...$values, ...$parameters];
        }
        [$edits, $parameters] = $this->publicationScope();
        $conditions[] = ('EXISTS (SELECT 1 FROM ' . Tables::PUBLICATION . ' p WHERE p.publisher_id=owner.id AND (')
            . $edits . '))';

        // The type keys in publicationScope are scalars, the scope ID sets are arrays.
        return [implode(' OR ', $conditions), [...$values, ...$parameters]];
    }

    /** @return array{string, list<list<string>>} SQL identifiers are internal fixed callers, never input */
    private function scope(string $action, string $publisher, ?string $publication = null): array
    {
        $publishers = [];
        $publications = [];
        $grants = array_filter($this->grants, static fn(array $grant): bool => $grant['action_key'] === $action);
        foreach ($grants as $grant) {
            if ('global' === $grant['scope_key']) {
                return ['1=1', []];
            }
            if (null !== $grant['publisher_id']) {
                $publishers[] = (string) $grant['publisher_id'];
            }
            if (null !== $grant['publication_id']) {
                $publications[] = (string) $grant['publication_id'];
            }
        }
        $conditions = [];
        $values = [];
        if ([] !== $publishers) {
            $conditions[] = $publisher . ' IN (?)';
            $values[] = array_values(array_unique($publishers));
        }
        if (null !== $publication && [] !== $publications) {
            $conditions[] = $publication . ' IN (?)';
            $values[] = array_values(array_unique($publications));
        }

        return [[] === $conditions ? '1=0' : implode(' OR ', $conditions), $values];
    }

    /** @return array{string, list<mixed>} */
    private function publicationScope(?string $filter = null): array
    {
        $conditions = [];
        $values = [];
        foreach ($this->types->definitions() as $type) {
            if (null !== $filter && $type->key !== $filter) {
                continue;
            }
            [$scope, $parameters] = $this->scope($type->manageAction, 'p.publisher_id', 'p.id');
            $conditions[] = '(p.type_key=? AND (' . $scope . '))';
            $values[] = $type->key;
            foreach ($parameters as $parameter) {
                $values[] = $parameter;
            }
        }

        return [[] === $conditions ? '1=0' : implode(' OR ', $conditions), $values];
    }

    /** @return array<string, mixed>|false Authorized reference only; no publisher name. */
    public function publisher(Identity $id): array|false
    {
        [$editable, $values] = $this->publisherScope();
        $types = array_map(
            static fn(mixed $value) => \is_array($value) ? ArrayParameterType::STRING : ParameterType::STRING,
            $values,
        );
        $values[] = $id->bytes();
        $types[] = ParameterType::BINARY;

        return $this->connection->fetchAssociative(
            ('SELECT owner.id,owner.public_uuid,owner.version,owner.profile_visibility visibility FROM '
                . Tables::ACCOUNT . ' owner
            WHERE ') . PublisherQueries::eligible('owner') . ' AND (' . $editable . ') AND owner.public_uuid=? '
            . ReaderConnection::shareLock($this->connection) . '',
            $values,
            $types,
        );
    }

    /** @return list<array<string, mixed>> */
    public function publications(string $publisher, ?Identity $after, int $limit, ?string $type = null): array
    {
        [$conditions, $values] = $this->publicationScope($type);
        if (null !== $type) {
            // This is a candidate filter, not an authorization grant. The application
            // rechecks current readability before counting a row toward its page.
            [$private, $privateValues] = $this->scope(CoreAction::PublicationReadPrivate->value, 'p.publisher_id', 'p.id');
            $conditions = '(' . $conditions
                . ") AND p.moderation_state='clear' AND ((p.state='published' AND p.visibility IN ('public','registered')) OR ("
                . $private . '))';
            $values = [...$values, ...$privateValues];
        }
        $bindings = array_map(
            static fn(mixed $value) => \is_array($value) ? ArrayParameterType::STRING : ParameterType::STRING,
            $values,
        );
        array_unshift($values, $publisher);
        array_unshift($bindings, ParameterType::STRING);
        $cursor = '';
        if (null !== $after) {
            $cursor = ' AND p.public_uuid>?';
            $values[] = $after->bytes();
            $bindings[] = ParameterType::BINARY;
        }

        return $this->connection->fetchAllAssociative(
            'SELECT p.*,c.canonical_schedule_id,c.event_status,c.spoken_locale,l.context_content_id,'
            . PublicationQueries::mainAudience(true) . (' main_audience_ok
            FROM ' . Tables::PUBLICATION . ' p LEFT JOIN ' . Tables::CONTENT . ' c ON c.id=p.id LEFT JOIN '
                . Tables::COLLECTION . ' l ON l.id=p.id
            WHERE p.publisher_id=? AND (') . $conditions . ')' . $cursor . ' ORDER BY p.public_uuid LIMIT ' . ($limit
                + 1) . ' ' . ReaderConnection::shareLock($this->connection) . '',
            $values,
            $bindings,
        );
    }
}
