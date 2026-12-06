<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Extension\Contract\Type\EnumQueryAttribute;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Calendify\Core\Shared\Text\PublicationTexts;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Candidate keys/scores only. Core admits current metadata before any text/name hydration.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") One of the dependencies is the KEY constant of a supplied type.
 */
final readonly class CatalogueQueries
{
    /** @param list<string> $schedules Current admitted internal root keys
     * @param list<array{roots:non-empty-list<string>,types:non-empty-list<string>}> $scopeGroups Exact installed parent/child-type relationships
     * @param array{id:string,kind:string,type:string,version:string,categories:list<string>,location:?string,track:?string,collection:?string}|null $similarity
     * @param array{root:string,kind:?string,incoming:bool,account:?string,main:?string}|null                                                        $relation    Current admitted root, kind and direction
     */
    public function __construct(
        private Connection $connection,
        private array $schedules = [],
        private array $scopeGroups = [],
        private ?string $attributeKind = null,
        private ?string $personalAccount = null,
        private ?array $similarity = null,
        private ?string $publisher = null,
        private ?string $context = null,
        private ?array $relation = null,
        private ?string $mainCollection = null,
    ) {}

    /** @return list<array<string,mixed>> At most 1000 publication /100 publisher keys, no text or type payloads. */
    public function candidates(CatalogueQuery $query, string $kind, string $after, bool $anonymous = false): array
    {
        if ((null !== $query->schedules) !== ([] !== $this->schedules)) {
            throw new LogicException('catalogue.schedule_scope_not_admitted');
        }
        if ((null !== $query->context) !== (null !== $this->context)) {
            throw new LogicException('catalogue.context_scope_not_admitted');
        }
        if ((null !== $query->publisher) !== (null !== $this->publisher)) {
            throw new LogicException('catalogue.publisher_scope_not_admitted');
        }
        if ((null !== $query->mainCollection) !== (null !== $this->mainCollection)) {
            throw new LogicException('catalogue.main_collection_scope_not_admitted');
        }

        return match ($kind) {
            'publication' => $this->publications($query, $after, $anonymous),
            'publisher' => $this->publishers($query, $after),
            default => throw new LogicException('catalogue.invalid_candidate_kind'),
        };
    }

    /** @return list<array<string,mixed>> */
    private function publications(CatalogueQuery $query, string $after, bool $anonymous): array
    {
        [$score, $matches, $parameters] = $this->textMatch($query);
        $parameters['after'] = $after;
        $types = ['after' => ParameterType::BINARY];
        $where = $this->identityScope($query, $parameters);
        // Necessary anonymous candidate conditions only. Current publication metadata,
        // optional main-audience consistency and full Core admission still follow.
        if ($anonymous) {
            $where .= " AND p.visibility='public' AND p.state='published' AND p.moderation_state='clear'";
        }
        if (null !== $query->category) {
            $where .= (' AND EXISTS(SELECT 1 FROM ' . Tables::PUBLICATION_FACET . ' assigned JOIN ' . Tables::FACET . ' category ON category.id=assigned.facet_id
                WHERE assigned.publication_id=p.id AND category.kind_key=\'calendify.category\' AND category.public_uuid=:category)');
            $parameters['category'] = $query->category->bytes();
            $types['category'] = ParameterType::BINARY;
        }
        $where .= $this->assignedPlace($query, $parameters, $types);
        $where .= $this->personal($query, $parameters);
        $where .= $this->ownerSelection($query, $parameters, $types);
        $where .= $this->similaritySelection($query, $score, $parameters, $types);
        $source = $this->publicationSource($query);
        if ([] !== $this->schedules) {
            $source = ('content scoped FORCE INDEX (canonical_schedule_id) STRAIGHT_JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=scoped.id');
            $where .= $this->scopePredicate($parameters, $types);
        }

        return $this->connection->fetchAllAssociative(
            'SELECT p.public_uuid,p.version,' . $score . ' score FROM ' . $source . '
            WHERE p.public_uuid>:after' . $where . ' AND ' . $matches . ' ORDER BY p.public_uuid LIMIT '
            . self::batchSize('publication'),
            $parameters,
            $types,
        );
    }

    /** Native matching is the only text predicate on every filter/sort/policy path.
     * @return array{string,string,array<string,mixed>}
     */
    private function textMatch(CatalogueQuery $query, bool $publisher = false): array
    {
        if ('' === $query->text) {
            return ['0', '1=1', []];
        }
        $native = $publisher
            ? 'MATCH(p.display_name) AGAINST(:nativeWords IN BOOLEAN MODE)'
            : ('(SELECT MAX(MATCH(document.title,document.summary,document.body) AGAINST(:nativeWords IN BOOLEAN MODE))
                FROM ' . Tables::PUBLICATION_SEARCH_DOCUMENT . ' document WHERE document.publication_id=p.id)');

        return [
            'COALESCE(' . $native . ',0)',
            $native . '>0',
            ['nativeWords' => PublicationTexts::nativeQuery($query->text)],
        ];
    }

    /** @param array<string,mixed> $parameters */
    private function identityScope(CatalogueQuery $query, array &$parameters): string
    {
        $where = '';
        if (null !== $this->relation) {
            $where .= $this->relationPredicate($parameters);
        }
        if (null !== $this->context) {
            $where .= ' AND contextual.context_content_id=:selectedContext';
            $parameters['selectedContext'] = $this->context;
        }
        if (null !== $this->publisher) {
            $where .= ' AND p.publisher_id=:selectedPublisher';
            $parameters['selectedPublisher'] = $this->publisher;
        }
        if (null !== $this->mainCollection) {
            $where .= ' AND p.main_collection_id=:selectedMainCollection';
            $parameters['selectedMainCollection'] = $this->mainCollection;
        }
        if (\in_array($query->kind, ['content', 'collection'], true)) {
            $where .= ' AND p.kind=:kind';
            $parameters['kind'] = $query->kind;
        }
        if (null !== $query->attributes) {
            $where .= ' AND p.kind=:attributeKind';
            $parameters['attributeKind'] = match ($this->attributeKind) {
                'content' => 'content',
                'collection' => 'collection',
                default => throw new LogicException('catalogue.attribute_scope_not_admitted'),
            };
        }
        if (null !== $query->type) {
            $where .= ' AND p.type_key=:type';
            $parameters['type'] = $query->type;
        }

        return $where;
    }

    /** @param array<string,mixed> $parameters */
    private function relationPredicate(array &$parameters): string
    {
        $relation = $this->relation ?? throw new LogicException('relation.scope_missing');
        $parameters['relationRoot'] = $relation['root'];
        if (null !== $relation['kind']) {
            $parameters['relationKind'] = $relation['kind'];

            return ' AND event_link.' . ($relation['incoming'] ? 'to_id' : 'from_id')
                . '=:relationRoot AND event_link.relation_key=:relationKind';
        }
        $parameters['relationActor'] = $relation['account'] ?? throw new LogicException('relation.actor_missing');
        if (null !== $relation['main']) {
            $parameters['relationMain'] = $relation['main'];
        }

        $shared = null === $relation['main'] ? '' : ' OR p.main_collection_id=:relationMain';

        return " AND p.id<>:relationRoot AND p.type_key='calendify.event' AND (" . $this->ownedPredicate(
            ':relationActor',
        ) . $shared . ')';
    }

    /** Indexed scalar ownership checks stay behind the publication UUID frontier in every batch.
     * The placeholder comes only from the two named internal predicates below.
     */
    private function ownedPredicate(string $placeholder): string
    {
        return $this->ownershipResolved() . ('
            AND (EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' owned_scope JOIN ' . Tables::OWNERSHIP_MEMBER . ' personal_owner ON personal_owner.scope_id=owned_scope.id
                WHERE owned_scope.publication_id=p.id AND owned_scope.resolved=1 AND personal_owner.account_id=')
            . $placeholder . ' ' . ReaderConnection::shareLock($this->connection) . (')
            OR EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' owned_scope JOIN ' . Tables::OWNERSHIP_MEMBER . ' personal_owner ON personal_owner.scope_id=owned_scope.id
                WHERE owned_scope.publisher_id=p.publisher_id AND owned_scope.resolved=1 AND personal_owner.account_id=')
            . $placeholder . ' ' . ReaderConnection::shareLock($this->connection) . '))';
    }

    /** A publisher owner still requires the individual resource's resolved ownership scope. */
    private function ownershipResolved(): string
    {
        return ('(SELECT resource_scope.resolved FROM ' . Tables::OWNERSHIP_SCOPE
                . ' resource_scope WHERE resource_scope.publication_id=p.id ')
            . ReaderConnection::shareLock($this->connection) . ')=1';
    }

    /** @param array<string,mixed> $parameters
     * @param array<string,ParameterType|ArrayParameterType> $types
     */
    private function assignedPlace(CatalogueQuery $query, array &$parameters, array &$types): string
    {
        if (null === $query->location && null === $query->country) {
            return '';
        }
        $predicate = $this->placePredicate($query, $parameters, $types);
        $index = null !== $query->location ? 'uq_location_uuid'
            : (null === $query->postalCode ? 'ix_location_country' : 'ix_location_country_postal_v1');
        $lock = null === $query->country ? '' : ' ' . ReaderConnection::shareLock($this->connection) . '';

        return (' AND (EXISTS(SELECT 1 FROM ' . Tables::CONTENT . ' own_content JOIN ' . Tables::LOCATION
                . ' l FORCE INDEX (') . $index . ') ON l.id=own_content.location_id
                WHERE own_content.id=p.id AND ' . $predicate . $lock . (')
            OR EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_LOCATION . ' room JOIN ' . Tables::LOCATION
                . ' l FORCE INDEX (') . $index . ') ON l.id=room.location_id
                WHERE room.collection_id=p.id AND ' . $predicate . $lock . '))';
    }

    /** @param array<string,mixed> $parameters
     * @param array<string,ParameterType|ArrayParameterType> $types
     */
    private function placePredicate(CatalogueQuery $query, array &$parameters, array &$types): string
    {
        $where = [];
        if (null !== $query->location) {
            $where[] = 'l.public_uuid=:location';
            $parameters['location'] = $query->location->bytes();
            $types['location'] = ParameterType::BINARY;
        }
        if (null !== $query->country) {
            $where[] = 'l.country_code=:country';
            $parameters['country'] = $query->country->value;
        }
        if (null !== $query->postalCode) {
            $where[] = 'l.postal_code_key_v1=:postal';
            $parameters['postal'] = $query->postalCode;
            $types['postal'] = ParameterType::BINARY;
        }

        return implode(' AND ', $where);
    }

    /** Current own-state predicates never grant publication read rights.
     * @param array<string,mixed> $parameters
     */
    private function personal(CatalogueQuery $query, array &$parameters): string
    {
        if (null === $query->personal) {
            return '';
        }
        $parameters['personalAccount'] = $this->personalAccount ?? throw new LogicException(
            'catalogue.personal_scope_not_admitted',
        );

        return match ($query->personal) {
            // This unique scalar lookup avoids MariaDB materializing all resource scopes per keyset batch.
            'owned' => ' AND ' . $this->ownedPredicate(':personalAccount'),
            'subscriptions' => (' AND (EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' own_follow WHERE own_follow.account_id=:personalAccount
                    AND own_follow.collection_id=p.id AND own_follow.state=\'active\' ') . ReaderConnection::shareLock(
                $this->connection,
            ) . (')
                OR EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_RUN . ' own_run JOIN ' . Tables::COLLECTION_SUBSCRIPTION
                . ' own_start ON own_start.run_id=own_run.id
                    WHERE own_run.collection_id=p.id AND own_start.account_id=:personalAccount AND own_start.state=\'active\' ')
                . ReaderConnection::shareLock($this->connection) . '))',
            'favorites' => (' AND EXISTS(SELECT 1 FROM ' . Tables::PERSONAL_SELECTION . ' own_favorite WHERE own_favorite.account_id=:personalAccount
                AND own_favorite.publication_id=p.id AND own_favorite.kind IN (\'like\',\'agenda\') ')
                . ReaderConnection::shareLock($this->connection) . ')',
            default => throw new LogicException('catalogue.personal_scope_not_admitted'),
        };
    }

    /** Direct ownership is distinct from publisher ownership. Current genuine coowners/publisher owners
     * may inspect it; this predicate never grants publication read rights.
     *
     * @param array<string,mixed> $parameters
     * @param array<string,mixed> $types
     */
    private function ownerSelection(CatalogueQuery $query, array &$parameters, array &$types): string
    {
        if (null === $query->owner) {
            return '';
        }
        $parameters['selectedOwner'] = $query->owner->bytes();
        $types['selectedOwner'] = ParameterType::BINARY;
        $parameters['ownershipViewer'] = $this->personalAccount ?? throw new LogicException(
            'catalogue.owner_scope_not_admitted',
        );

        return (' AND EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' direct_scope
            JOIN ' . Tables::OWNERSHIP_MEMBER . ' selected_member ON selected_member.scope_id=direct_scope.id
            JOIN ' . Tables::ACCOUNT . ' selected_account ON selected_account.id=selected_member.account_id
            WHERE direct_scope.publication_id=p.id AND direct_scope.resolved=1 AND selected_account.public_uuid=:selectedOwner
                AND (EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_MEMBER . ' inspecting_member WHERE inspecting_member.scope_id=direct_scope.id
                        AND inspecting_member.account_id=:ownershipViewer ') . ReaderConnection::shareLock(
            $this->connection,
        ) . (')
                    OR EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' publisher_scope JOIN '
            . Tables::OWNERSHIP_MEMBER . ' publisher_owner ON publisher_owner.scope_id=publisher_scope.id
                        WHERE publisher_scope.publisher_id=p.publisher_id AND publisher_scope.resolved=1
                            AND publisher_owner.account_id=:ownershipViewer ') . ReaderConnection::shareLock(
                $this->connection,
            ) . ')) ' . ReaderConnection::shareLock($this->connection) . ')';
    }

    /** @param array<string,mixed> $parameters
     * @param array<string,mixed> $types
     */
    private function similaritySelection(
        CatalogueQuery $query,
        string &$score,
        array &$parameters,
        array &$types,
    ): string {
        if (null === $query->similarTo) {
            return '';
        }
        $similarity = $this->similarity($parameters, $types);
        $predicate = '(' . $similarity . ')>0';
        if (null !== ($this->similarity['collection'] ?? null)) {
            $parameters['similarCollection'] = $this->similarity['collection'];
            $collection = 'p.main_collection_id=:similarCollection';
            $predicate = '0' === $similarity ? $collection : '(' . $predicate . ' OR ' . $collection . ')';
            // Keep the plain indexed equality for attribute-free anchors.
            $similarity = '((' . $similarity . ')*2)+(CASE WHEN ' . $collection . ' THEN 1 ELSE 0 END)';
        }
        if ('' === $query->text) {
            $score = '(' . $score . ')+(' . $similarity . ')';
        }

        return ' AND p.id<>:similarId AND p.kind=:similarKind AND p.type_key=:similarType AND ' . $predicate;
    }

    /** Deterministic shared category count + own assigned place + built-in session track; no private preference input.
     * @param array<string,mixed> $parameters
     * @param array<string,mixed> $types
     */
    private function similarity(array &$parameters, array &$types): string
    {
        $anchor = $this->similarity ?? throw new LogicException('catalogue.similarity_scope_not_admitted');
        $parameters += [
            'similarId' => $anchor['id'],
            'similarKind' => $anchor['kind'],
            'similarType' => $anchor['type'],
        ];
        $scores = ['0'];
        if ([] !== $anchor['categories']) {
            $parameters['similarCategories'] = $anchor['categories'];
            $types['similarCategories'] = ArrayParameterType::STRING;
            $scores[] = ('(SELECT COUNT(*) FROM ' . Tables::PUBLICATION_FACET
                . ' similar_category WHERE similar_category.publication_id=p.id AND similar_category.facet_id IN (:similarCategories))');
        }
        if (null !== $anchor['location']) {
            $parameters['similarLocation'] = $anchor['location'];
            $scores[] = ('(CASE WHEN EXISTS(SELECT 1 FROM ' . Tables::CONTENT
                . ' similar_place WHERE similar_place.id=p.id AND similar_place.location_id=:similarLocation) THEN 1 ELSE 0 END)');
        }
        if (SessionType::KEY === $anchor['type'] && null !== $anchor['track']) {
            $parameters['similarTrack'] = $anchor['track'];
            $scores[] = ('(CASE WHEN EXISTS(SELECT 1 FROM ' . Tables::CONTENT . ' similar_track WHERE similar_track.id=p.id
                AND JSON_UNQUOTE(JSON_EXTRACT(similar_track.attributes,\'$.schema\')) =\'urn:calendify:payload:content-session:1\'
                AND JSON_TYPE(JSON_EXTRACT(similar_track.attributes,\'$.data.track\'))=\'STRING\'
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(similar_track.attributes,\'$.data.track\'))=BINARY :similarTrack) THEN 1 ELSE 0 END)');
        }

        return implode('+', $scores);
    }

    private function publicationSource(CatalogueQuery $query): string
    {
        if (null !== $this->relation) {
            return null === $this->relation['kind']
                ? 'publication p FORCE INDEX (uq_public_uuid)'
                : ('publication_link event_link STRAIGHT_JOIN ' . Tables::PUBLICATION . ' p ON p.id=event_link.')
                . ($this->relation['incoming'] ? 'from_id' : 'to_id');
        }
        if (null !== $this->context) {
            return 'collection contextual JOIN ' . Tables::PUBLICATION . ' p ON p.id=contextual.id';
        }
        if (null !== $query->attributes) {
            return 'publication p FORCE INDEX (ix_publication_type)';
        }

        return 'owned' === $query->personal ? 'publication p FORCE INDEX (uq_public_uuid)' : 'publication p';
    }

    /** @param array<string,mixed> $parameters
     * @param array<string,ParameterType|ArrayParameterType> $types
     */
    private function scopePredicate(array &$parameters, array &$types): string
    {
        $parameters['schedules'] = $this->schedules;
        $types['schedules'] = ArrayParameterType::STRING;
        $pairs = [];
        foreach ($this->scopeGroups as $index => $group) {
            $rootKey = 'scopeRoots' . $index;
            $typeKey = 'scopeTypes' . $index;
            $parameters[$rootKey] = $group['roots'];
            $parameters[$typeKey] = $group['types'];
            $types[$rootKey] = $types[$typeKey] = ArrayParameterType::STRING;
            $pairs[] = '(scoped.canonical_schedule_id IN (:' . $rootKey . ') AND p.type_key IN (:' . $typeKey . '))';
        }

        return ' AND scoped.canonical_schedule_id IN (:schedules) AND (' . implode(' OR ', $pairs) . ')';
    }

    /** Keep keyset termination and physical SQL limits in one place. */
    public static function batchSize(string $kind): int
    {
        return match ($kind) {
            'publication' => 1000,
            'publisher' => 100,
            default => throw new LogicException('catalogue.invalid_candidate_kind'),
        };
    }

    /** @return list<array<string,mixed>> Names are predicates, not returned before admission. */
    private function publishers(CatalogueQuery $query, string $after): array
    {
        [$score, $matches, $parameters] = $this->textMatch($query, true);
        $parameters['after'] = $after;

        return $this->connection->fetchAllAssociative(
            'SELECT p.id,p.public_uuid,p.version,' . $score . (' score FROM ' . Tables::ACCOUNT . ' p') . '
            WHERE p.public_uuid>:after AND ' . PublisherQueries::eligible('p') . ' AND ' . $matches
            . ' ORDER BY p.public_uuid LIMIT ' . self::batchSize('publisher'),
            $parameters,
            ['after' => ParameterType::BINARY],
        );
    }

    /** Build the owned-entry SQL selection; Core supplies the independent current read predicate.
     * @return array{string,array<string,mixed>,array<string,ParameterType|ArrayParameterType>}
     */
    public function ownedEntrySelection(CatalogueQuery $query): array
    {
        $account = $this->personalAccount ?? throw new LogicException('catalogue.personal_scope_not_admitted');
        [, $matches, $parameters] = $this->textMatch($query);
        $parameters['ownedAccount'] = $account;
        $types = [];
        $where = $this->identityScope($query, $parameters);
        // The owned union already proves direct/publisher membership in this SELECT.
        $where .= ' AND ' . $this->ownershipResolved();
        $source = ('(SELECT direct_scope.publication_id id FROM ' . Tables::OWNERSHIP_MEMBER . ' member
                JOIN ' . Tables::OWNERSHIP_SCOPE . ' direct_scope ON direct_scope.id=member.scope_id
                WHERE member.account_id=:ownedAccount AND direct_scope.resolved=1 AND direct_scope.publication_id IS NOT NULL
            UNION SELECT pub.id FROM ' . Tables::OWNERSHIP_MEMBER . ' member JOIN ' . Tables::OWNERSHIP_SCOPE . ' space_scope ON space_scope.id=member.scope_id
                JOIN ' . Tables::PUBLICATION . ' pub ON pub.publisher_id=space_scope.publisher_id
                WHERE member.account_id=:ownedAccount AND space_scope.resolved=1 AND space_scope.publisher_id IS NOT NULL) owned
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=owned.id JOIN ' . Tables::CONTENT . ' c ON c.id=p.id');

        return [' FROM ' . $source . ' WHERE 1=1' . $where . ' AND ' . $matches, $parameters, $types];
    }

    /** Candidate keys only; Core independently admits current roots and their flag.
     * @return list<array<string,mixed>>
     */
    public function eligibleCollections(string $after): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT p.public_uuid,p.version FROM ' . Tables::PUBLICATION . ' p
            JOIN ' . Tables::COLLECTION . ' c ON c.id=p.id WHERE c.discovery_eligible=1 AND p.public_uuid>?
            ORDER BY p.public_uuid LIMIT 100',
            [$after],
            [ParameterType::BINARY],
        );
    }

    /** @param list<string> $ids Currently admitted publication keys
     * @return list<string> Current eligible roots, never a permission grant
     */
    public function eligibleKeys(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                ('SELECT id FROM ' . Tables::COLLECTION . '
            WHERE id IN (?) AND discovery_eligible=1 ORDER BY id ') . ReaderConnection::shareLock($this->connection)
                . '',
                [$ids],
                [ArrayParameterType::STRING],
            ),
        );
    }

    /** Current subtype fields for admitted roots, without text or payload hydration; locking follows the caller's transaction.
     * @param list<array<string,mixed>> $rows At most 100 current matching identities
     *
     * @return list<array<string,mixed>>
     */
    public function temporalMetadata(array $rows): array
    {
        if (\count($rows) > 100) {
            throw new LogicException('catalogue.invalid_temporal_scope');
        }
        $details = [];
        foreach (
            [
                'content' => 'canonical_schedule_id,event_status,spoken_locale',
                'collection' => 'context_content_id',
            ] as $kind => $fields
        ) {
            $keys = array_map(static fn(array $row): string => (string) $row['id'],
                array_values(array_filter($rows, static fn(array $row): bool => $kind === $row['kind'])));
            if ([] === $keys) {
                continue;
            }
            foreach (
                $this->connection->fetchAllAssociative(
                    'SELECT id,' . $fields . ' FROM ' . Tables::authoredDetail($kind) . ' WHERE id IN (?) ORDER BY id '
                    . ReaderConnection::shareLock($this->connection) . '',
                    [$keys],
                    [ArrayParameterType::STRING],
                ) as $detail
            ) {
                $details['p' . $detail['id']] = $detail;
            }
        }
        $result = [];
        foreach ($rows as $row) {
            if ('publisher' !== $row['kind']) {
                $result[] = $row + ($details['p' . $row['id']] ?? throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                ))
                    + [
                        'canonical_schedule_id' => null,
                        'event_status' => null,
                        'spoken_locale' => null,
                        'context_content_id' => null,
                    ];
            }
        }

        return $result;
    }

    /** One maintained fixed unit per admitted content; all other definitions remain canonical.
     * Caller owns the maintained-source and fixed-provider preparation-identity guards.
     *
     * @param list<string> $contents Currently admitted content keys, at most 500
     *
     * @return list<array<string,string|null>>
     */
    public function singleFixedTimes(array $contents): array
    {
        if ([] === $contents || \count($contents) > 500) {
            throw new LogicException('catalogue.invalid_temporal_scope');
        }
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT r.content_id,r.shape,r.start_date,r.end_date,r.start_utc,r.end_utc
            FROM (SELECT content_id,MIN(id) rule_id FROM ' . Tables::TIME_RULE . (' WHERE content_id IN (?) GROUP BY content_id HAVING COUNT(*)=1) single_rule
            STRAIGHT_JOIN ' . Tables::TIME_RULE . ' r ON r.id=single_rule.rule_id
            LEFT JOIN ') . Tables::OCCURRENCE_OVERRIDE . ' o ON o.rule_id=r.id
            WHERE r.read_supported=1 AND o.id IS NULL
            ORDER BY r.content_id ') . ReaderConnection::shareLock($this->connection) . '',
            [$contents],
            [ArrayParameterType::STRING],
        );

        return $rows;
    }

    /** Necessary fixed-time predicate only; unsupported/overridden units remain canonical.
     * @param non-empty-list<string> $contents Already admitted content keys
     *
     * @return list<string> Proven nonmatches, never an authorization or successful result
     */
    public function fixedTimeNonmatches(array $contents, string $state, string $today, string $now): array
    {
        if (!\in_array($state, ['current', 'upcoming'], true)) {
            throw new LogicException('catalogue.invalid_temporal_scope');
        }
        $matches = "((r.shape='date' AND r.start_date<=:today AND r.end_date>:today)
            OR (r.shape='zoned' AND r.start_utc<=:now AND r.end_utc>:now))";
        if ('upcoming' === $state) {
            $matches .= " OR (r.shape IN ('date','unknown') AND r.start_date>:today) OR (r.shape='zoned' AND r.start_utc>:now)";
        }

        return $this->fixedNonmatches($contents, $matches, ['today' => $today, 'now' => $now]);
    }

    /** @param list<string> $contents
     * @param array<string,string> $parameters
     *
     * @return list<string>
     */
    private function fixedNonmatches(array $contents, string $matches, array $parameters): array
    {
        if (\count($contents) > 500) {
            throw new LogicException('catalogue.invalid_temporal_scope');
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.content_id,COUNT(*) units,
            MIN(IF(r.read_supported=1 AND o.id IS NULL,1,0)) supported,
            MAX(IF(' . $matches . (',1,0)) matches_time FROM ' . Tables::TIME_RULE . ' r
            LEFT JOIN ' . Tables::OCCURRENCE_OVERRIDE . ' o ON o.rule_id=r.id
            WHERE r.content_id IN (:contents) AND r.shape<>\'relative\' GROUP BY r.content_id ')
            . ReaderConnection::shareLock($this->connection) . '',
            ['contents' => $contents] + $parameters,
            ['contents' => ArrayParameterType::STRING],
        );
        // Global catalogue dates have no personal anchor. This is the same absolute-only
        // partition used by canonical definition capture, including contents with no rules.
        $nonmatches = array_values(array_diff($contents, array_map(strval(...), array_column($rows, 'content_id'))));
        foreach ($rows as $row) {
            if ((bool) $row['supported'] && !(bool) $row['matches_time']) {
                $nonmatches[] = (string) $row['content_id'];
            }
        }

        return $nonmatches;
    }

    /** Reject units without absolute rules and entirely supported, override-free fixed originals outside a finite viewer window.
     * Caller retains the existing maintained-source/preparation-identity guard; unknown units use canonical evaluation.
     *
     * @param list<string> $contents Current independently admitted content keys, at most 500
     *
     * @return list<string>
     */
    public function fixedDateNonmatches(array $contents, ReadWindow $window, string $mode): array
    {
        if (!\in_array($mode, ['overlap', 'starts'], true)) {
            throw new LogicException('catalogue.invalid_temporal_scope');
        }
        $dateStart = 'starts' === $mode ? ' AND r.start_date>=:dateFrom' : '';
        $utcStart = 'starts' === $mode ? ' AND r.start_utc>=:utcFrom' : '';
        $matches = "((r.shape IN ('date','unknown') AND r.start_date<:dateUntil
                AND (r.end_date>:dateFrom OR (r.end_date IS NULL AND r.start_date>=:dateFrom))" . $dateStart . ")
            OR (r.shape='zoned' AND r.start_utc<:utcUntil
                AND (r.end_utc>:utcFrom OR (r.end_utc IS NULL AND r.start_utc>=:utcFrom))" . $utcStart . '))';

        return $this->fixedNonmatches($contents, $matches, [
            'dateFrom' => (string) $window->dateFrom,
            'dateUntil' => (string) $window->dateUntil,
            'utcFrom' => $window->utcFrom->format('Y-m-d H:i:s.u'),
            'utcUntil' => $window->utcUntil->format('Y-m-d H:i:s.u'),
        ]);
    }

    /** Read only after Core admits the anchor. Publication locking serializes assignment/payload writes.
     * @param array<string,mixed> $root
     *
     * @return array{id:string,kind:string,type:string,version:string,categories:list<string>,location:?string,track:?string,collection:?string}
     */
    public function similarityAnchor(array $root): array
    {
        $content = 'content' === $root['kind'] ? $this->connection->fetchAssociative(
            ('SELECT c.location_id,p.main_collection_id,
            CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(c.attributes,\'$.schema\')) =\'urn:calendify:payload:content-session:1\'
                AND JSON_TYPE(JSON_EXTRACT(c.attributes,\'$.data.track\'))=\'STRING\'
                THEN JSON_UNQUOTE(JSON_EXTRACT(c.attributes,\'$.data.track\')) ELSE NULL END track
            FROM ' . Tables::CONTENT . ' c JOIN ' . Tables::PUBLICATION . ' p ON p.id=c.id WHERE c.id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$root['id']],
        ) : false;
        $categories = $this->connection->fetchFirstColumn(
            ('SELECT assigned.facet_id FROM ' . Tables::PUBLICATION_FACET . ' assigned
            JOIN ' . Tables::FACET . ' category ON category.id=assigned.facet_id WHERE assigned.publication_id=?
            AND category.kind_key=\'calendify.category\' ORDER BY assigned.facet_id ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$root['id']],
        );

        return [
            'id' => (string) $root['id'],
            'kind' => (string) $root['kind'],
            'type' => (string) $root['type_key'],
            'version' => (string) $root['version'],
            'categories' => array_map(strval(...), $categories),
            'location' => false === $content || null === $content['location_id'] ? null
                : (string) $content['location_id'],
            'track' => false === $content || !\is_string($content['track']) || '' === $content['track'] ? null
                : $content['track'],
            'collection' => false === $content || null === $content['main_collection_id'] ? null
                : (string) $content['main_collection_id'],
        ];
    }

    /** Owned scalar reads occur only after Core admission of these candidate IDs.
     * @param non-empty-list<string> $publications
     * @param non-empty-array<string,EnumQueryAttribute> $attributes
     *
     * @return list<array<string,mixed>>
     */
    public function attributeValues(array $publications, string $kind, string $schema, array $attributes): array
    {
        if (\count($publications) > 100) {
            throw new LogicException('catalogue.invalid_attribute_scope');
        }
        $table = Tables::authoredDetail($kind);
        $payload = 'content' === $kind ? 'owned.attributes' : 'owned.settings';
        $selector = 'JSON_UNQUOTE(JSON_EXTRACT(' . $payload . ",'$.schema'))";
        $fields = ['p.id', 'p.version', $selector . ' payload_schema'];
        foreach (array_values($attributes) as $index => $attribute) {
            // The trusted descriptor admits a single identifier, never a client JSON path.
            $extract = 'JSON_EXTRACT(' . $payload . ",'$.data." . $attribute->property . "')";
            $fields[] = 'CASE WHEN ' . $selector . '=:schema THEN JSON_TYPE(' . $extract . ') ELSE NULL END datatype'
                . $index;
            $fields[] = 'CASE WHEN ' . $selector . '=:schema THEN JSON_UNQUOTE(' . $extract . ') ELSE NULL END value'
                . $index;
        }

        return $this->connection->fetchAllAssociative(
            'SELECT ' . implode(',', $fields) . (' FROM ' . Tables::PUBLICATION . ' p JOIN ') . $table . ' owned ON owned.id=p.id
            WHERE p.id IN (:publications) ORDER BY p.id ' . ReaderConnection::shareLock($this->connection) . '',
            ['publications' => $publications, 'schema' => $schema],
            ['publications' => ArrayParameterType::STRING],
        );
    }

    /** Current matching source versions for already admitted candidates only.
     * @param non-empty-list<string> $publications
     *
     * @return list<array<string,mixed>>
     */
    public function placeWitnesses(array $publications, CatalogueQuery $query): array
    {
        $parameters = ['publications' => $publications];
        $types = ['publications' => ArrayParameterType::STRING];
        $predicate = $this->placePredicate($query, $parameters, $types);

        return $this->connection->fetchAllAssociative(
            ('SELECT p.id publication_id,p.publisher_id,l.id location_id,l.publisher_id location_publisher_id,l.version
            FROM ' . Tables::PUBLICATION . ' p JOIN ' . Tables::LOCATION . ' l ON (EXISTS(SELECT 1 FROM '
                . Tables::CONTENT . ' c WHERE c.id=p.id AND c.location_id=l.id)
                OR EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_LOCATION . ' r WHERE r.collection_id=p.id AND r.location_id=l.id))
            WHERE p.id IN (:publications) AND ') . $predicate . ' ORDER BY p.id,l.id ' . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            $parameters,
            $types,
        );
    }
}
