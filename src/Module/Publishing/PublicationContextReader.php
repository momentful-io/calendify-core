<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\Publisher;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\ContextCollection;
use Calendify\Core\Api\Publishing\Dto\ContextCollectionPage;
use Calendify\Core\Api\Publishing\Dto\PublicationContext;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Publishing\Persistence\MainCollectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Shared\Text\PublicationTexts;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Generator;

/** Bounded current root/context/membership policy before minimal title/name hydration.
 * Public values and shared policy/SQL collaborators express one read operation; no related get calls.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PublicationContextReader
{
    public function __construct(
        private InheritanceScope $inheritanceScope,
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private CollectionDiscovery $collectionDiscoveryForAnchored,
        private PublicationQueries $publicationQueries,
        private Persistence\CollectionTimeQueries $collectionTimeQueries,
        private MainCollectionQueries $mainCollectionQueries,
        private PublisherQueries $publisherQueries,
        private PublisherAccess $publisherAccess,
        private RoleGrants $roleGrants,
        private CollectionPeriods $collectionPeriods,
        private ?PublicationKind $expectedKind = null,
    ) {}

    public function contextCollections(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale,
        ?Identity $after,
        int $limit,
    ): ContextCollectionPage {
        $this->query($locale, $limit);

        return $this->transactionManager->read(
            function () use ($actor, $id, $locale, $after, $limit): ContextCollectionPage {
                $access = $this->publicationAccess;
                $account = $access->actor($actor);
                $root = $access->metadata(
                    $id,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: null !== $account,
                );
                if (false === $root || (null !== $this->expectedKind && $root['kind'] !== $this->expectedKind->value)
                    || !$access->readable($root, $account)) {
                    throw new AuthorizationDenied($account, 'publication.read', $id, 'resource.not_found');
                }
                $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
                $top = [];
                foreach ($this->contentBatches($root, $account, $scope) as $sources) {
                    $this->contextCandidates($sources, $account, $scope, $after, $limit, $top);
                }
                $more = \count($top) > $limit;
                $selected = \array_slice(array_values($top), 0, $limit);
                $collections = self::links(
                    rows: array_column($selected, 'collection'),
                    locale: $locale,
                    publicationQueries: $this->publicationQueries,
                );
                $contexts = self::links(
                    rows: array_column($selected, 'context'),
                    locale: $locale,
                    publicationQueries: $this->publicationQueries,
                );
                $items = [];
                foreach ($selected as $index => $pair) {
                    $period = $this->collectionPeriods->view(
                        (string) $pair['collection']['id'],
                        (string) $pair['collection']['access_version'],
                    );
                    $items[] = new ContextCollection($collections[$index], $contexts[$index], $period);
                }
                $last = end($items);

                return new ContextCollectionPage(
                    $id,
                    $items,
                    $more && false !== $last ? $last->collection->id : null,
                    strtolower($locale),
                );
            },
        );
    }

    private function query(string $locale, int $limit): void
    {
        if ($limit < 1 || $limit > 100 || \strlen($locale) > 35
            || !preg_match(
                '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/',
                $locale,
            )) {
            throw new InvalidInput('request.invalid');
        }
    }

    public function read(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale,
        ?Identity $after,
        int $limit,
    ): PublicationContext {
        $this->query($locale, $limit);

        return $this->transactionManager->read(
            function () use ($actor, $id, $locale, $after, $limit): PublicationContext {
                $access = $this->publicationAccess;
                $account = $access->actor($actor);
                $root = $access->metadata(
                    $id,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: null !== $account,
                );
                if (false === $root || (null !== $this->expectedKind && $root['kind'] !== $this->expectedKind->value)
                    || !$access->readable($root, $account)) {
                    throw new AuthorizationDenied($account, 'publication.read', $id, 'resource.not_found');
                }
                $publiclyReadable = null === $account;
                if (null !== $account) {
                    // The optional main-audience observation depends on registration; use actual anonymous facts.
                    $publicRows = $this->publicationQueries->readMetadata([$id->bytes()],
                        InheritanceScope::SamePublisher === $this->inheritanceScope,
                        false);
                    $publiclyReadable = isset($publicRows[0]) && $access->readable($publicRows[0], null);
                }

                $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
                $parents = $this->parents($root, $account, $scope);
                $sources = array_map(static fn(array $row): string => (string) $row['id'], [$root, ...$parents]);
                $rows = $this->collections($sources, $parents, $account, $scope, $after, $limit);
                $more = \count($rows) > $limit;
                $collections = self::links(
                    rows: \array_slice($rows, 0, $limit),
                    locale: $locale,
                    publicationQueries: $this->publicationQueries,
                );
                $last = end($collections);

                return new PublicationContext(
                    $id,
                    $this->publisher((string) $root['publisher_id'], $account),
                    self::links(rows: $parents, locale: $locale, publicationQueries: $this->publicationQueries),
                    $collections,
                    $more && false !== $last ? $last->id : null,
                    strtolower($locale),
                    $publiclyReadable,
                    $this->contextTimezone($parents),
                    $this->mainCollection($root, $account, $scope, $locale),
                );
            },
        );
    }

    /** @param array<string,mixed> $root
     * @return list<array<string,mixed>>
     */
    private function parents(array $root, ?AccountAuthority $account, PublicationReadScope $scope): array
    {
        $result = [];
        $row = $root;
        for ($depth = 0; $depth < 2; ++$depth) {
            $parent = 'content' === $row['kind'] ? $row['canonical_schedule_id'] : $row['context_content_id'];
            if (null === $parent) {
                break;
            }
            $row = $this->publicationQueries->contextMetadata(
                (string) $parent,
                InheritanceScope::SamePublisher === $this->inheritanceScope,
                null !== $account,
            );
            if (false === $row || !$this->publicationAccess->readable($row, $account, $scope)) {
                break;
            }
            $result[] = $row;
        }

        return $result;
    }

    /** @param list<string> $sources
     * @param list<array<string,mixed>> $parents Already displayed separately
     *
     * @return list<array<string,mixed>> At most limit+1 readable unique collection rows
     */
    private function collections(
        array $sources,
        array $parents,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        ?Identity $after,
        int $limit,
    ): array {
        $excluded = array_column($parents, 'id');
        $result = [];
        do {
            $uuids = $this->mainCollectionQueries->containing($sources, $after, 100);
            $rows = $this->publicationQueries->readMetadata(
                $uuids,
                InheritanceScope::SamePublisher === $this->inheritanceScope,
                null !== $account,
            );
            foreach (($this->publicationAccess)->readableBatch($rows, $account, $scope) as $row) {
                if (\in_array($row['id'], $excluded, true)) {
                    continue;
                }
                $result[] = $row;
                if (\count($result) > $limit) {
                    return $result;
                }
            }
            $last = end($uuids);
            $after = false === $last ? null : Identity::fromBytes($last);
        } while (100 === \count($uuids));

        return $result;
    }

    /** @param list<array<string,mixed>> $rows Already admitted selected rows only
     * @return list<PublicationLink>
     */
    public static function links(array $rows, string $locale, PublicationQueries $publicationQueries): array
    {
        $texts = new PublicationTexts();
        $languages = [];
        foreach ($rows as $row) {
            $languages = [...$languages, ...$texts->chain($locale, (string) $row['default_locale'])];
        }
        $titles = [];
        foreach (
            ($publicationQueries)->linkTitles(
                array_map(static fn(array $row): string => (string) $row['id'], $rows),
                array_values(array_unique($languages)),
            ) as $text
        ) {
            $titles['p' . $text['publication_id']][strtolower((string) $text['locale'])] = (string) $text['title'];
        }
        $links = [];
        foreach ($rows as $row) {
            $title = null;
            $language = null;
            foreach ($texts->chain($locale, (string) $row['default_locale']) as $candidate) {
                if (isset($titles['p' . $row['id']][$candidate])) {
                    $title = $titles['p' . $row['id']][$candidate];
                    $language = $candidate;
                    break;
                }
            }
            $links[] = new PublicationLink(
                Identity::fromBytes((string) $row['public_uuid']),
                PublicationKind::from((string) $row['kind']),
                (string) $row['type_key'],
                $title,
                $language,
            );
        }

        return $links;
    }

    private function publisher(string $id, ?AccountAuthority $account): ?Publisher
    {
        $queries = $this->publisherQueries;
        $rows = $queries->pagePublishers([$id]);
        $row = $rows[0] ?? null;
        if (null === $row || !$this->publisherAccess->readable($row, $account)) {
            return null;
        }
        $name = $queries->name($id);

        return new Publisher(
            Identity::fromBytes((string) $row['public_uuid']),
            $name,
            (string) $row['visibility'],
            (string) $row['version'],
        );
    }

    /** @param list<array<string,mixed>> $parents Independently admitted canonical/context parents. */
    private function contextTimezone(array $parents): ?string
    {
        foreach ($parents as $parent) {
            if ('content' !== $parent['kind']) {
                continue;
            }
            $rules = $this->collectionTimeQueries->contextRules((string) $parent['id']);
            if (1 !== \count($rules) || FixedRuleProvider::KEY !== $rules[0]['provider_key']
                || 'zoned' !== $rules[0]['shape']
                || !\is_string($rules[0]['timezone'])) {
                return null;
            }

            return (new LocalTimeResolver())->timezone($rules[0]['timezone'])->getName();
        }

        return null;
    }

    /** @param array<string,mixed> $root Already admitted; its main collection grants no access. */
    private function mainCollection(
        array $root,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        string $locale,
    ): ?PublicationLink {
        if (null === $root['main_collection_id']) {
            return null;
        }
        $row = $this->publicationQueries->contextMetadata(
            (string) $root['main_collection_id'],
            InheritanceScope::SamePublisher === $this->inheritanceScope,
            null !== $account,
        );
        if (false === $row) {
            return null;
        }
        if (!$this->publicationAccess->readable($row, $account, $scope)) {
            return null;
        }

        return self::links(rows: [$row], locale: $locale, publicationQueries: $this->publicationQueries)[0];
    }

    /** @param array<string,mixed> $root
     * @return Generator<int,list<array<string,mixed>>>
     */
    private function contentBatches(array $root, ?AccountAuthority $account, PublicationReadScope $scope): Generator
    {
        if ('content' === $root['kind']) {
            yield [$root];

            return;
        }
        // This is relationship metadata, not an anchored temporal evaluation.
        yield from $this->collectionDiscoveryForAnchored->fromRoot($root, $account, $scope);
    }

    /** @param list<array<string,mixed>> $sources Already admitted source contents
     * @param array<string,array{collection:array<string,mixed>,context:array<string,mixed>}> $top
     */
    private function contextCandidates(
        array $sources,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        ?Identity $after,
        int $limit,
        array &$top,
    ): void {
        $owners = [];
        foreach ($sources as $source) {
            $owners['p' . $source['id']] = $source;
        }
        $keys = array_map(static fn(array $row): string => (string) $row['id'], array_values($owners));
        do {
            $rows = $this->publicationQueries->contextCollections(
                $keys,
                $after,
                InheritanceScope::SamePublisher === $this->inheritanceScope,
                null !== $account,
            );
            foreach (($this->publicationAccess)->readableBatch($rows, $account, $scope) as $row) {
                $top[bin2hex((string) $row['public_uuid'])] = [
                    'collection' => $row,
                    'context' => $owners['p' . $row['context_content_id']],
                ];
                ksort($top, \SORT_STRING);
                $top = \array_slice($top, 0, $limit + 1, true);
            }
            $last = end($rows);
            $after = false === $last ? null : Identity::fromBytes((string) $last['public_uuid']);
            if (\count($top) > $limit && null !== $after && bin2hex($after->bytes()) >= array_key_last($top)) {
                break;
            }
        } while (100 === \count($rows));
    }
}
