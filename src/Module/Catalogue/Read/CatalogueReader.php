<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\Dto\CatalogueOccurrencePage;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EventRelationChoices;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Dto\PublicationPreview;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Relation\EventRelations;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryCandidate;
use Calendify\Core\Extension\Contract\Type\EnumQueryAttribute;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Catalogue\Persistence\CatalogueQueries;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Persistence\ProgrammeRunQueries;
use Calendify\Core\Module\Publishing\EventRelationWorkflow;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentQueries;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentsUnavailable;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Read\SearchDocumentRecovery;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Text\PublicationTexts;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Generator;
use HashContext;
use LogicException;
use Psr\Clock\ClockInterface;

/** Current policy, effective-language predicates and bounded top-page selection within one read operation.
 * @phpstan-type DiscoveryScope array{languages:?non-empty-list<string>,startable:?bool,upcoming:bool,excluded:array<string,true>}
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class CatalogueReader implements CatalogueReaderInterface
{
    /** @param (Closure(list<DiscoveryCandidate>):array<array-key,mixed>)|null $permutation
     * @param DiscoveryScope|null $discovery
     * @param array{source:Identity,kind:?string,incoming:bool}|null $relation  Adjacency kind, or null for owned/shared-main choices
     */
    public function __construct(
        private readonly CataloguePresentation $presentation,
        private readonly NativeCatalogueSearch $nativeSearch,
        private readonly OwnedEntryCatalogue $ownedEntries,
        private readonly CatalogueOccurrences $occurrenceProjection,
        private readonly SeriesDefinitions $seriesDefinitions,
        private readonly Connection $connection,
        private readonly TypeRegistry $types,
        private readonly SignedReadCursor $cursors,
        private readonly RuleRegistry $rules,
        private readonly OperationAvailability $operationAvailability,
        private readonly TransactionManager $transactionManager,
        private readonly PublicationAccess $publicationAccess,
        private readonly PublicationQueries $publicationQueries,
        private readonly TextQueries $textQueries,
        private readonly SearchDocumentRecovery $searchDocumentRecovery,
        private readonly ReadFreshness $readFreshness,
        private readonly SearchDocumentQueries $searchDocumentQueries,
        private readonly CatalogueQueries $catalogueQueries,
        private readonly CollectionDiscovery $collectionDiscoveryForCompactForAnchored,
        private readonly ProgrammeRunQueries $programmeRunQueries,
        private readonly FreshnessQueries $freshnessQueries,
        private readonly EventRelationWorkflow $eventRelationWorkflow,
        private readonly PublisherQueries $publisherQueries,
        private readonly PublisherAccess $publisherAccess,
        private readonly PersonalSourceQueries $personalSourceQueries,
        private readonly RoleGrants $roleGrants,
        private readonly InstallationGuard $installationGuard,
        private readonly CalendarMemberships $calendarMembershipsForCompact,
        private readonly RuleQueries $ruleQueries,
        private readonly bool $mainConsistency = true,
        private ?string $sectionContext = null,
        private ?Closure $permutation = null,
        private readonly ?ClockInterface $clock = null,
        private ?array $discovery = null,
        private ?array $relation = null,
        private readonly int $totalCap = 1000,
        private readonly ReadLimits $readLimits = new ReadLimits(),
    ) {
        if ($totalCap < 1 || $totalCap > 1000000) {
            throw new InvalidInput('catalogue.invalid_total_cap');
        }
    }

    /** Internal configured discovery scope; ordinary catalogue queries retain their existing binding. */
    /** @param (Closure(list<DiscoveryCandidate>):array<array-key,mixed>)|null $permutation
     * @param DiscoveryScope|null $discovery
     */
    public function forSection(string $context, ?Closure $permutation = null, ?array $discovery = null): self
    {
        $reader = clone $this;
        $reader->sectionContext = $context;
        $reader->permutation = $permutation;
        $reader->discovery = $discovery;
        $reader->relation = null;

        return $reader;
    }

    /** @param array<array-key,mixed> $ids
     * @return list<PublicationPreview>
     */
    public function previews(?AuthenticatedAccount $actor, array $ids, string $locale = 'en'): array
    {
        new CatalogueQuery(locale: $locale);
        if (!array_is_list($ids) || \count($ids) > 500
            || !array_all(
                $ids,
                static fn(mixed $id): bool => $id instanceof Identity,
            )) {
            throw new InvalidInput('catalogue.invalid_known_ids');
        }
        /** @var list<Identity> $ids */
        if ([] === $ids) {
            return [];
        }

        return $this->transactionManager->read(function () use ($actor, $ids, $locale): array {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $keys = array_values(array_unique(array_map(static fn(Identity $id): string => $id->bytes(), $ids)));
            $rows = $this->publicationQueries->readMetadata($keys, $this->mainConsistency, null !== $account);
            $rows = $access->readableBatch($rows, $account);
            $texts = [] === $rows ? [] : $this->textQueries->titles($rows, $locale);
            $previews = [];
            foreach ($rows as $row) {
                [$fields, $languages] = (new PublicationTexts())->select(
                    $texts['p' . $row['id']] ?? [],
                    $locale,
                    (string) $row['default_locale'],
                );
                $type = $this->types->find((string) $row['type_key']);
                $previews[bin2hex((string) $row['public_uuid'])] = new PublicationPreview(
                    Identity::fromBytes((string) $row['public_uuid']),
                    PublicationKind::from((string) $row['kind']),
                    (string) $row['type_key'],
                    (string) $row['version'],
                    $fields['title'] ?? '',
                    $languages['title'] ?? null,
                    null !== $type,
                    $type?->describe()->personallyStartable ?? false,
                );
            }

            return array_values(
                array_filter(array_map(static fn(string $key) => $previews[bin2hex($key)] ?? null, $keys)),
            );
        });
    }

    public function read(?AuthenticatedAccount $actor, CatalogueQuery $query): CataloguePage
    {
        $this->requireAvailable($query);
        if (null !== $query->type) {
            $this->types->definition($query->type);
        }

        return $this->display($actor, fn(): CataloguePage => $this->current($actor, $query));
    }

    private function requireAvailable(CatalogueQuery $query): void
    {
        $query->dates?->boundaryWindow($this->readLimits->maxWindowDays);
        if (null === $this->relation && null === $query->personal && null === $query->schedules
            && null === $query->context
            && null === $query->owner
            && null === $query->mainCollection) {
            $this->operationAvailability->require('catalogue.read');
        }
        if ('' !== $query->text) {
            $this->operationAvailability->require('content.search');
        }
    }

    /** @template T
     * @param callable():T $read
     *
     * @return T
     */
    private function display(?AuthenticatedAccount $actor, callable $read): mixed
    {
        for ($attempt = 0; ; ++$attempt) {
            try {
                return $this->transactionManager->read($read);
            } catch (SearchDocumentsUnavailable $missing) {
                if ($attempt >= 1) {
                    throw new OperationFailed(
                        'evaluation.incomplete',
                        previous: $missing,
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
                $this->searchDocumentRecovery->repair($actor, $missing);
            }
        }
    }

    private function current(?AuthenticatedAccount $actor, CatalogueQuery $query): CataloguePage
    {
        $access = $this->publicationAccess;
        $account = $access->actor($actor);
        $this->requirePersonalOwner($query, $account);
        $continuation = $this->continuation($query->cursor);
        $attributes = null === $query->attributes
            ? []
            : $this->types->queryAttributes(
                (string) $query->type,
                $query->attributes,
            );
        $similarity = $this->similarityScope($query, $account, $access);
        $publisher = $this->publisherScope($query, $account);
        $contextRoot = $this->contextScope($query, $account, $access);
        $freshness = $this->readFreshness->acquire();
        $flat = $this->ownedPage(
            $query,
            $account,
            $access,
            $publisher['id'] ?? null,
            $contextRoot,
            $continuation,
            $freshness->checks->source(),
        );
        if (null !== $flat) {
            return $flat;
        }
        $this->assureSearch($query, $freshness);
        $liveSearch = '' !== $query->text;
        $hash = $this->witness($query, $actor, $attributes, $publisher['version'] ?? null, $liveSearch);
        $native = $this->nativePage($query, $account, $hash, $continuation, $liveSearch);
        if (null !== $native) {
            return $native;
        }
        if (!$liveSearch) {
            hash_update($hash, json_encode($similarity, JSON_THROW_ON_ERROR));
        }
        $source = $this->providerOrder(
            $this->candidates(
                $query,
                $account,
                $access,
                $attributes,
                $similarity,
                publisher: $publisher['id'] ?? null,
                context: $contextRoot,
            ),
        );

        return $this->stableRankedPage($query, $account, $source, $hash, $continuation, !$liveSearch);
    }

    private function requirePersonalOwner(CatalogueQuery $query, ?AccountAuthority $account): void
    {
        if (null === $query->personal && null === $query->owner) {
            return;
        }
        if (null === $account || null !== $account->client
            || 'user' !== $this->personalSourceQueries->personalOwnerKind($account)) {
            throw new AuthorizationDenied(
                $account, 'catalogue.personal', publicCode: null === $account
                ? 'catalogue.personal_authentication_required' : 'selection.interactive_owner_required',
            );
        }
    }

    /** @return array{string,array{int,string,string,string}}|null */
    private function continuation(?string $cursor): ?array
    {
        if (null === $cursor) {
            return null;
        }
        [$context, $position] = $this->cursors->decodeCatalogue($cursor);

        return [$context, $this->position($position)];
    }

    /** @param array<mixed> $position
     * @return array{int,string,string,string}
     */
    private function position(array $position): array
    {
        if (!array_is_list($position) || 4 !== \count($position) || !\is_int($position[0]) || $position[0] < 0
            || !array_all(\array_slice($position, 1), static fn(mixed $value): bool => \is_string($value))) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
        $date = (string) $position[1];
        $uuid = (string) $position[2];
        $kind = (string) $position[3];
        $this->positionFields($date, $uuid, $kind);

        return [$position[0], $date, $uuid, $kind];
    }

    private function positionFields(string $date, string $uuid, string $kind): void
    {
        if ('' !== $date
            && !preg_match(
                '/\A(?:(?:[0-9]{20}\|)?[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:.]{8,15}(?:\|[0-9]{4,5}-[0-9]{2}-[0-9]{2})?|[a-f0-9]{64}|native\/1:[a-f0-9]{16}:[0-9]{20}|native\/2:[a-f0-9]{16})\z/',
                $date,
            )
            || !\in_array($kind, ['content', 'collection', 'publisher'], true)) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
        Identity::fromString($uuid);
    }

    /** @return array{id:string,kind:string,type:string,version:string,categories:list<string>,location:?string,track:?string,collection:?string}|null */
    private function similarityScope(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        PublicationAccess $access,
    ): ?array {
        if (null === $query->similarTo) {
            return null;
        }
        $rows = $this->publicationQueries->readMetadata([$query->similarTo->bytes()],
            $this->mainConsistency,
            null !== $account);
        $root = $rows[0] ?? null;
        if (null === $root
            || !$access->readable(
                $root,
                $account,
                new PublicationReadScope(account: $account, roleGrants: $this->roleGrants),
            )) {
            throw new AuthorizationDenied($account, 'publication.read', $query->similarTo, 'resource.not_found');
        }
        $this->types->definition((string) $root['type_key']);
        $anchor = $this->catalogueQueries->similarityAnchor($root);
        $anchor['collection'] = $this->readableCollection($anchor['collection'], $account, $access);

        return $anchor;
    }

    /** A hidden collection must not disclose grouping through recommendations or relation choices. */
    private function readableCollection(?string $id, ?AccountAuthority $account, PublicationAccess $access): ?string
    {
        if (null === $id) {
            return null;
        }
        $row = $this->publicationQueries->contextMetadata($id, $this->mainConsistency, null !== $account);

        return false !== $row && 'collection' === $row['kind']
        && $access->readable(
            $row,
            $account,
            new PublicationReadScope(account: $account, roleGrants: $this->roleGrants),
        ) ? $id : null;
    }

    /** @return array{id:string,version:string}|null Current metadata only; publisher scope never grants publication access. */
    private function publisherScope(CatalogueQuery $query, ?AccountAuthority $account): ?array
    {
        if (null === $query->publisher) {
            return null;
        }
        $row = $this->publisherQueries->find($query->publisher);
        if (false === $row || !$this->publisherAccess->readable($row, $account)) {
            throw new AuthorizationDenied($account, 'publisher.read', $query->publisher, 'resource.not_found');
        }

        return ['id' => (string) $row['id'], 'version' => (string) $row['version']];
    }

    /** An independently readable content context; its key scopes candidates but never grants child authority. */
    private function contextScope(CatalogueQuery $query, ?AccountAuthority $account, PublicationAccess $access): ?string
    {
        if (null === $query->context) {
            return null;
        }
        $row = $this->publicationQueries->readMetadata([$query->context->bytes()],
            $this->mainConsistency,
            null !== $account)[0] ?? null;
        if (null === $row
            || !$access->readable(
                $row,
                $account,
                new PublicationReadScope(account: $account, roleGrants: $this->roleGrants),
            )) {
            throw new AuthorizationDenied($account, 'publication.read', $query->context, 'resource.not_found');
        }
        if ('content' !== $row['kind']) {
            throw new InvalidInput('catalogue.invalid_context_scope');
        }

        return (string) $row['id'];
    }

    /** Try the indexed owned-entry path and preserve canonical fallback for other queries.
     * @param array{string,array{int,string,string,string}}|null $continuation
     */
    private function ownedPage(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        PublicationAccess $access,
        ?string $publisher,
        ?string $contextRoot,
        ?array $continuation,
        bool $verifySource,
    ): ?CataloguePage {
        if (null !== $account && null === $this->sectionContext && null === $this->permutation
            && null === $this->relation
            && OwnedEntryCatalogue::supports($query)
            && ($this->rules->preparationVersions()[FixedRuleProvider::KEY][0] ?? null)
            === RuleRegistry::FIXED_PREPARATION_IDENTITY
            && !$verifySource) {
            $store = $this->scopedStore(
                $query,
                $account,
                $access,
                new PublicationReadScope(account: $account, roleGrants: $this->roleGrants),
                null,
                $publisher,
                $contextRoot,
            );

            return $this->ownedEntries->read($account, $query, $store, $continuation);
        }

        return null;
    }

    /** @param array{id:string,kind:string,type:string,version:string,categories:list<string>,location:?string,track:?string,collection:?string}|null $similarity */
    private function scopedStore(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        PublicationAccess $access,
        PublicationReadScope $scope,
        ?array $similarity,
        ?string $publisher,
        ?string $context,
    ): CatalogueQueries {
        $viewer = null !== $query->personal || null !== $query->owner ? $account?->id : null;
        $attributeKind = null === $query->attributes ? null : $this->types->definition((string) $query->type)->kind->value;
        $main = $this->mainScope($query, $account, $access, $scope);
        if (null === $query->schedules) {
            return new CatalogueQueries(
                $this->connection,
                attributeKind: $attributeKind,
                personalAccount: $viewer,
                similarity: $similarity,
                publisher: $publisher,
                context: $context,
                relation: $this->relationScope($account, $access),
                mainCollection: $main,
            );
        }
        $this->readFreshness->acquire();
        $children = $this->contextChildren();
        $rows = $this->publicationQueries->readMetadata(
            array_map(static fn(Identity $id): string => $id->bytes(), $query->schedules),
            $this->mainConsistency,
            null !== $account,
        );
        $roots = [];
        foreach ($rows as $row) {
            $roots[bin2hex((string) $row['public_uuid'])] = $row;
        }
        $ids = $groups = [];
        foreach ($query->schedules as $id) {
            $row = $roots[bin2hex($id->bytes())] ?? throw new AuthorizationDenied(
                $account,
                'publication.read',
                $id,
                'resource.not_found',
            );
            $access->requireCollection($row, $account, $scope);
            $this->types->definition((string) $row['type_key']);
            $contentTypes = $children[(string) $row['type_key']] ?? throw new InvalidInput(
                'catalogue.invalid_schedule_scope',
            );
            $ids[] = (string) $row['id'];
            $groups[(string) $row['type_key']]['roots'][] = (string) $row['id'];
            $groups[(string) $row['type_key']]['types'] = $contentTypes;
        }
        foreach ($this->freshnessQueries->scopedStates($ids) as $state) {
            if ((bool) $state['maintenance']) {
                throw new OperationFailed(
                    'installation.read_freshness_maintenance',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'installation.unavailable',
                );
            }
        }

        return new CatalogueQueries(
            $this->connection,
            $ids,
            array_values($groups),
            $attributeKind,
            $viewer,
            $similarity,
            $publisher,
            $context,
            mainCollection: $main,
        );
    }

    private function mainScope(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        PublicationAccess $access,
        PublicationReadScope $scope,
    ): ?string {
        if (null === $query->mainCollection) {
            return null;
        }
        $row = $access->metadata(
            $query->mainCollection,
            mainConsistency: $this->mainConsistency,
            registered: null !== $account,
        );
        if (false === $row) {
            throw new AuthorizationDenied($account, 'publication.read', $query->mainCollection, 'resource.not_found');
        }
        $access->requireCollection($row, $account, $scope);

        return (string) $row['id'];
    }

    /** @param list<array<string,mixed>> $batch
     * @return list<array<string,mixed>>
     */
    private function metadata(string $kind, array $batch, bool $registered): array
    {
        if ([] === $batch) {
            return [];
        }
        // Publication metadata already follows public UUID order in SQL. Publisher locking
        // follows internal keys, so only those rows need sorting for the visible witness.
        if ('publication' === $kind) {
            return $this->publicationQueries->readMetadata(
                array_map(static fn(array $row): string => (string) $row['public_uuid'], $batch),
                $this->mainConsistency,
                $registered,
            );
        }
        $rows = $this->publisherQueries->pagePublishers(
            array_map(static fn(array $row): string => (string) $row['id'], $batch),
        );
        usort($rows, static function (array $left, array $right): int {
            return strcmp((string) $left['public_uuid'], (string) $right['public_uuid']);
        });

        return $rows;
    }

    /** Known adjacency is a data scope, not directory browsing or a grant to related content.
     * @return array{root:string,kind:?string,incoming:bool,account:?string,main:?string}|null
     */
    private function relationScope(?AccountAuthority $account, PublicationAccess $access): ?array
    {
        if (null === $this->relation) {
            return null;
        }
        ['source' => $id, 'kind' => $kind, 'incoming' => $incoming] = $this->relation;
        $row = $access->metadata($id, mainConsistency: $this->mainConsistency, registered: null !== $account);
        if (false === $row || !$access->readable($row, $account)) {
            throw new AuthorizationDenied($account, 'publication.read', $id, 'resource.not_found');
        }
        if (EventType::KEY !== $row['type_key']) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        if (null === $kind) {
            return $this->relationChoiceScope($row, $account, $access);
        }

        return [
            'root' => (string) $row['id'],
            'kind' => $kind,
            'incoming' => $incoming,
            'account' => null,
            'main' => null,
        ];
    }

    /** @param array<string,mixed> $row
     * @return array{root:string,kind:null,incoming:bool,account:string,main:?string}
     */
    private function relationChoiceScope(array $row, ?AccountAuthority $account, PublicationAccess $access): array
    {
        if (null === $account) {
            throw new OperationFailed(
                'access.denied',
                failureKind: FailureKind::AccessDenied,
                failureCode: 'access.denied',
            );
        }
        $access->requireAction($account, $row, $this->types->definition(EventType::KEY)->manageAction);
        $this->eventRelationWorkflow->requireSource($row, $account);

        return [
            'root' => (string) $row['id'],
            'kind' => null,
            'incoming' => false,
            'account' => $account->id,
            'main' => null !== $row['main_collection_id'] ? $this->readableCollection(
                (string) $row['main_collection_id'],
                $account,
                $access,
            ) : null,
        ];
    }

    /** @return array<string,non-empty-list<string>> Current model relationships, not hard-coded type keys. */
    private function contextChildren(): array
    {
        $children = [];
        foreach ($this->types->definitions() as $definition) {
            if (PublicationKind::Entry === $definition->kind && null !== $definition->contextType) {
                $children[$definition->contextType][] = $definition->key;
            }
        }

        return $children;
    }

    private function assureSearch(CatalogueQuery $query, ReadFreshnessState $freshness): void
    {
        if ('' === $query->text || !$freshness->checks->source()) {
            return;
        }
        $different = $this->searchDocumentQueries->differences();
        if ([] !== $different) {
            throw new SearchDocumentsUnavailable($different);
        }
    }

    /** @param array<string,EnumQueryAttribute> $attributes
     */
    private function witness(
        CatalogueQuery $query,
        ?AuthenticatedAccount $actor,
        array $attributes,
        ?string $publisherVersion = null,
        bool $liveSearch = false,
    ): HashContext {
        $inputs = [
            'catalogue/5-native-convenience',
            $query->context(),
            null === $actor
                ? null
                : [
                    (string) $actor->id,
                    $actor->securityVersion,
                    (string) $actor->clientCredential,
                    (string) $actor->sessionFamily,
                ],
            $this->attributeContext($query, $attributes),
            $liveSearch ? 'live-search/1' : 'current-source/1',
        ];
        if ('' !== $query->text) {
            $inputs[] = ['native-expression/2-single-positive'];
        }
        if (null !== $this->sectionContext) {
            $inputs[] = ['discovery/1', $this->sectionContext];
        }
        if (null !== $this->relation) {
            $inputs[] = [
                'event-relations/1',
                (string) $this->relation['source'],
                $this->relation['kind'],
                $this->relation['incoming'],
            ];
        }
        if (!$liveSearch && null !== $publisherVersion) {
            $inputs[] = ['publisher/1', $publisherVersion];
        }
        $contextInput = json_encode($inputs, JSON_THROW_ON_ERROR);
        $hash = hash_init('sha256');
        hash_update($hash, $contextInput);

        return $hash;
    }

    /** @param array<string,EnumQueryAttribute> $attributes
     * @return array{string,string,array<string,array{string,string,non-empty-list<string>}>}|null
     */
    private function attributeContext(CatalogueQuery $query, array $attributes): ?array
    {
        if ([] === $attributes) {
            return null;
        }

        return [
            'payload-enum/1',
            $this->types->definition((string) $query->type)->payloadSchema,
            array_map(static fn(EnumQueryAttribute $attribute): array => $attribute->context(), $attributes),
        ];
    }

    /** @param array{string,array{int,string,string,string}}|null $continuation */
    private function nativePage(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        HashContext $hash,
        ?array $continuation,
        bool $liveSearch,
    ): ?CataloguePage {
        if (!$liveSearch || null !== $this->sectionContext || null !== $this->permutation || null !== $this->relation
            || !NativeCatalogueSearch::supports($query)) {
            return null;
        }
        $nativeContext = hash_copy($hash);
        hash_update($nativeContext, 'native-effective-documents/8-convenience');

        return $this->nativeSearch->read($account, $query, hash_final($nativeContext), $continuation);
    }

    /** @param Generator<int,array<string,mixed>> $source
     * @return Generator<int,array<string,mixed>>
     */
    private function providerOrder(Generator $source): Generator
    {
        return null === $this->permutation ? $source : $this->permuted($source);
    }

    /** @param iterable<array<string,mixed>> $source
     * @return Generator<int,array<string,mixed>> original witness order with verified provider ranks
     */
    private function permuted(iterable $source): Generator
    {
        $rows = [];
        $candidates = [];
        foreach ($source as $row) {
            $candidate = new DiscoveryCandidate(
                Identity::fromBytes((string) $row['public_uuid']),
                (string) $row['kind'],
                isset($row['type_key']) ? (string) $row['type_key'] : null,
            );
            $rows[$candidate->key()] = $row;
            $candidates[] = $candidate;
        }
        $permutation = $this->permutation ?? throw new LogicException('discovery.permutation_required');
        $order = $permutation($candidates);
        $positions = $this->permutationPositions($order, $rows);
        foreach ($rows as $key => $row) {
            $row['discovery_rank'] = $positions[$key];
            yield $row;
        }
    }

    /** @param array<array-key,mixed> $order
     * @param array<string,array<string,mixed>> $rows
     *
     * @return array<string,int>
     */
    private function permutationPositions(array $order, array $rows): array
    {
        if (!array_is_list($order) || \count($order) !== \count($rows)) {
            throw new OperationFailed(
                'discovery.provider_scope_violation',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $positions = [];
        foreach ($order as $key) {
            if (!\is_string($key) || !isset($rows[$key]) || isset($positions[$key])) {
                throw new OperationFailed(
                    'discovery.provider_scope_violation',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $positions[$key] = \count($order) - \count($positions);
        }

        return $positions;
    }

    /** @param array<string,EnumQueryAttribute> $attributes
     * @param array{id:string,kind:string,type:string,version:string,categories:list<string>,location:?string,track:?string,collection:?string}|null $similarity
     *
     * @return Generator<int,array<string,mixed>> only current admitted candidate metadata
     */
    private function candidates(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        PublicationAccess $access,
        array $attributes,
        ?array $similarity,
        bool $identityOrder = true,
        ?DateTimeImmutable $now = null,
        ?string $publisher = null,
        ?string $context = null,
    ): Generator {
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $store = $this->scopedStore($query, $account, $access, $scope, $similarity, $publisher, $context);
        $now ??= $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $dates = $this->dateSelection($query, $identityOrder, $now);
        $upcoming = $this->upcomingSelection($query, $now);
        $featured = $query->featured ? $this->featuredKeys($query, $account, $access, $scope) : null;
        foreach ($this->authorizedBatches($query, $account, $access, $scope, $store) as $rows) {
            $rows = null === $featured
                ? $rows
                : array_values(
                    array_filter($rows, static fn(array $row): bool => isset($featured['p' . $row['id']])),
                );
            $rows = $this->withAttributes($store, $query, $rows, $attributes);
            $rows = null === $dates ? $rows : $dates->select($rows, $account, $scope);
            $rows = null === $upcoming ? $rows : $this->withAvailability($rows, $upcoming, $account, $scope);
            yield from $identityOrder ? $this->withRanking($query, $rows) : $rows;
        }
    }

    private function dateSelection(CatalogueQuery $query, bool $identityOrder, DateTimeImmutable $now): ?CatalogueDates
    {
        if (null === $query->dates && null === $query->timeState && (!$identityOrder || 'date' !== $query->sort)) {
            return null;
        }

        return new CatalogueDates(
            seriesDefinitions: $this->seriesDefinitions,
            connection: $this->connection,
            rules: $this->rules,
            query: $query,
            readFreshness: $this->readFreshness,
            installationGuard: $this->installationGuard,
            catalogueQueries: $this->catalogueQueries,
            ruleQueries: $this->ruleQueries,
            publicationAccess: $this->publicationAccess,
            calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
            freshnessQueries: $this->freshnessQueries,
            sorting: $identityOrder && 'date' === $query->sort,
            now: $now,
        );
    }

    private function upcomingSelection(CatalogueQuery $query, DateTimeImmutable $now): ?CatalogueDates
    {
        if (null === ($this->discovery['languages'] ?? null) && !($this->discovery['upcoming'] ?? false)) {
            return null;
        }

        return new CatalogueDates(
            seriesDefinitions: $this->seriesDefinitions,
            connection: $this->connection,
            rules: $this->rules,
            query: new CatalogueQuery(
                timezone: $query->timezone, timeState: 'upcoming',
            ),
            readFreshness: $this->readFreshness,
            installationGuard: $this->installationGuard,
            catalogueQueries: $this->catalogueQueries,
            ruleQueries: $this->ruleQueries,
            publicationAccess: $this->publicationAccess,
            calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
            freshnessQueries: $this->freshnessQueries,
            now: $now,
        );
    }

    /** Current readable eligible roots and their readable absolute descendants. Same walker as calendar reads.
     * @return array<string,true>
     */
    private function featuredKeys(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        PublicationAccess $access,
        PublicationReadScope $scope,
    ): array {
        $store = $this->catalogueQueries;
        $walker = $this->collectionDiscoveryForCompactForAnchored;
        $keys = [];
        $after = str_repeat("\x00", 16);
        do {
            $batch = $store->eligibleCollections($after);
            $rows = $this->metadata('publication', $batch, null !== $account);
            $eligible = array_fill_keys(
                array_map(static fn(string $id): string => 'p' . $id,
                    $store->eligibleKeys(array_map(static fn(array $row): string => (string) $row['id'], $rows))),
                true,
            );
            foreach ($rows as $root) {
                if (!isset($eligible['p' . $root['id']]) || !$access->readable($root, $account, $scope)) {
                    continue;
                }
                $keys['p' . $root['id']] = true;
                if ('collection' === $query->kind) {
                    continue;
                }
                foreach ($this->featuredDescendants($root, $walker, $account, $scope) as $id) {
                    $keys['p' . $id] = true;
                }
            }
            $last = end($batch);
            $after = false === $last ? $after : (string) $last['public_uuid'];
        } while (100 === \count($batch));

        return $keys;
    }

    /** @param array<string,mixed> $root
     * @return Generator<int,string>
     */
    private function featuredDescendants(
        array $root,
        CollectionDiscovery $walker,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
    ): Generator {
        CalendarPreparationScope::maintenance(parent: (string) $root['id'], freshnessQueries: $this->freshnessQueries);
        foreach ($walker->fromRoot($root, $account, $scope) as $leaves) {
            foreach ($leaves as $leaf) {
                if (!$leaf['requires_anchor']) {
                    yield (string) $leaf['id'];
                }
            }
        }
    }

    /** @return Generator<int,list<array<string,mixed>>> Currently admitted predicate/version witnesses. */
    private function authorizedBatches(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        PublicationAccess $access,
        PublicationReadScope $scope,
        CatalogueQueries $store,
    ): Generator {
        $startable = $this->startableTypes();
        $publisherScopes = null === $account ? [] : $this->roleGrants->scopes($account->id, CoreAction::PublisherReadPrivate->value);
        $publisherAccess = $this->publisherAccess;
        foreach ($query->kinds() as $kind) {
            $batchSize = CatalogueQueries::batchSize($kind);
            $after = str_repeat("\x00", 16);
            do {
                $batch = $store->candidates($query, $kind, $after, null === $account);
                // Match scalar keys in larger SQL blocks; retain the existing bounded
                // authorization/temporal batches and identical UUID witness order.
                foreach (array_chunk($batch, 500) as $candidates) {
                    $rows = $this->metadata($kind, $candidates, null !== $account);
                    $byUuid = [];
                    foreach ($candidates as $candidate) {
                        $byUuid[bin2hex((string) $candidate['public_uuid'])] = $candidate;
                        $after = (string) $candidate['public_uuid'];
                    }
                    $admitted = [];
                    foreach (
                        array_filter($rows, fn(array $row): bool => $this->sectionCandidate($row, $startable),
                        ) as $row
                    ) {
                        if (!('publication' === $kind ? $access->readable($row, $account, $scope)
                            : $publisherAccess->readable($row, $account, $publisherScopes))) {
                            continue;
                        }
                        // Candidate predicates, authority and displayed fields share this view.
                        $admitted[] = $this->withCurrentScore(
                            $row,
                            $byUuid[bin2hex((string) $row['public_uuid'])],
                            $this->nativeRelevance($query),
                        );
                    }
                    yield $this->withPlaces($store, $query, $admitted);
                }
            } while ($batchSize === \count($batch));
        }
    }

    /** @return array<string,true> Installed model flags, never a hard-coded programme type list. */
    private function startableTypes(): array
    {
        $keys = [];
        if (null !== ($this->discovery['startable'] ?? null)) {
            foreach ($this->types->definitions() as $definition) {
                if ($definition->personallyStartable) {
                    $keys[$definition->key] = true;
                }
            }
        }

        return $keys;
    }

    /** Trusted section selection only; the caller still independently checks current authority.
     * @param array<string,mixed> $row
     * @param array<string,true> $startable
     */
    private function sectionCandidate(array $row, array $startable): bool
    {
        if (isset($this->discovery['excluded'][bin2hex((string) $row['public_uuid'])])) {
            return false;
        }
        $required = $this->discovery['startable'] ?? null;

        return null === $required
            || 'collection' === $row['kind']
            && isset($startable[(string) $row['type_key']]) === $required;
    }

    /** @param array<string,mixed> $row Independently admitted current metadata
     * @param array<string,mixed> $candidate Snapshot predicate/score, never authority
     *
     * @return array<string,mixed>
     */
    private function withCurrentScore(array $row, array $candidate, bool $native): array
    {
        $row += ['score' => $candidate['score'], 'kind' => 'publisher'];
        if ($native) {
            $row['native_rank'] = ['score' => $candidate['score']];
        }

        return $row;
    }

    private function nativeRelevance(CatalogueQuery $query): bool
    {
        return '' !== $query->text && 'relevance' === $query->sort;
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withPlaces(CatalogueQueries $store, CatalogueQuery $query, array $rows): array
    {
        if (null === $query->country || [] === $rows) {
            return $rows;
        }
        $witnesses = [];
        foreach (
            $store->placeWitnesses(array_map(static fn(array $row): string => (string) $row['id'], $rows),
                $query,
            ) as $place
        ) {
            if ((string) $place['publisher_id'] !== (string) $place['location_publisher_id']) {
                throw new OperationFailed(
                    'location.invalid_structure',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $witnesses[(string) $place['publication_id']][] = [
                (string) $place['location_id'],
                (string) $place['version'],
            ];
        }
        foreach ($rows as &$row) {
            $row['place_witness'] = $witnesses[(string) $row['id']] ?? throw new OperationFailed(
                'evaluation.context_changed', failureKind: FailureKind::Incomplete, failureCode: 'evaluation.incomplete',
            );
        }

        return $rows;
    }

    /** @param list<array<string,mixed>> $rows
     * @param array<string,EnumQueryAttribute> $attributes
     *
     * @return list<array<string,mixed>>
     */
    private function withAttributes(
        CatalogueQueries $store,
        CatalogueQuery $query,
        array $rows,
        array $attributes,
    ): array {
        if ([] === $rows || [] === $attributes) {
            return $rows;
        }
        $definition = $this->types->definition((string) $query->type);
        $values = [];
        foreach (array_chunk($rows, 100) as $chunk) {
            foreach (
                $store->attributeValues(array_map(static fn(array $row): string => (string) $row['id'], $chunk),
                    $definition->kind->value,
                    $definition->payloadSchema,
                    $attributes) as $value
            ) {
                $values[(string) $value['id']] = $value;
            }
        }
        $selected = [];
        foreach ($rows as $row) {
            $value = $values[(string) $row['id']] ?? throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
            if ((string) $value['version'] !== (string) $row['version']) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            if ($this->matchesAttributes($value, $definition->payloadSchema, $attributes, $query->attributes ?? [])) {
                $selected[] = $row;
            }
        }

        return $selected;
    }

    /** @param array<string,mixed> $value
     * @param non-empty-array<string,EnumQueryAttribute> $attributes
     * @param array<string,string> $requested
     */
    private function matchesAttributes(array $value, string $schema, array $attributes, array $requested): bool
    {
        if ($schema !== $value['payload_schema']) {
            throw new OperationFailed(
                'type.query_schema_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $matches = true;
        foreach (array_values($attributes) as $index => $attribute) {
            $actual = $value['value' . $index];
            if ('STRING' !== $value['datatype' . $index] || !\is_string($actual) || !$attribute->accepts($actual)) {
                throw new OperationFailed(
                    'type.query_schema_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $matches = $actual === $requested[$attribute->key] && $matches;
        }

        return $matches;
    }

    /** Preserve empty/past-only results; only independently readable current/future appointments promote a group.
     * @param list<array<string,mixed>> $rows
     *
     * @return list<array<string,mixed>>
     */
    private function withAvailability(
        array $rows,
        CatalogueDates $upcoming,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
    ): array {
        $selected = $upcoming->select($rows, $account, $scope);
        if ($this->discovery['upcoming'] ?? false) {
            return $selected;
        }
        $future = [];
        foreach ($selected as $row) {
            $future[(string) $row['kind'] . bin2hex((string) $row['public_uuid'])] = true;
        }
        foreach ($rows as &$row) {
            $row['discovery_upcoming'] = isset($future[(string) $row['kind'] . bin2hex((string) $row['public_uuid'])]);
        }

        return $rows;
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function withRanking(CatalogueQuery $query, array $rows): array
    {
        if ('popular' !== $query->sort) {
            return $rows;
        }
        $collections = array_values(array_filter($rows, static fn(array $row): bool => 'collection' === $row['kind']));
        $counts = $this->programmeRunQueries->subscriberCounts(
            array_map(static fn(array $row): string => (string) $row['id'], $collections),
        );
        foreach ($rows as &$row) {
            $row['popularity'] = 'collection' === $row['kind'] ? $counts['p' . $row['id']] ?? 0 : 0;
        }

        return $rows;
    }

    /** @param iterable<array<string,mixed>> $source
     * @param array{string,array{int,string,string,string}}|null $continuation
     */
    private function stableRankedPage(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        iterable $source,
        HashContext $hash,
        ?array $continuation,
        bool $captureSource,
    ): CataloguePage {
        return $this->rankedPage($query, $account, $source, $hash, $continuation, $captureSource);
    }

    /** Rank and page the canonical fallback in its existing witness order.
     * @param iterable<array<string,mixed>> $source
     * @param array{string,array{int,string,string,string}}|null $continuation
     */
    private function rankedPage(
        CatalogueQuery $query,
        ?AccountAuthority $account,
        iterable $source,
        HashContext $hash,
        ?array $continuation,
        bool $captureSource,
    ): CataloguePage {
        $after = $continuation[1] ?? null;
        $offset = null === $query->page ? 0 : ($query->page - 1) * $query->pageSize;
        $retained = $offset + $query->pageSize;
        $top = [];
        $worst = null;
        $total = 0;
        foreach ($source as $row) {
            $position = $this->rank($row, $query);
            $this->appendSourceWitness($hash, $row, $position, $captureSource);
            ++$total;
            if ($this->withinPage($position, $after, $worst, $query->sort)) {
                $row['position'] = $position;
                $top[] = $row;
            }
            if (\count($top) > $retained + 100) {
                $top = $this->trim($top, $retained + 1, $query->sort);
                $worst = $top[$retained]['position'] ?? null;
            }
        }
        $context = hash_final($hash);
        if (null !== $continuation && !hash_equals($continuation[0], $context)) {
            throw new OperationFailed('cursor.context_changed');
        }
        $top = $this->trim($top, $retained + 1, $query->sort);
        $more = \count($top) > $retained;
        $page = \array_slice($top, $offset, $query->pageSize);
        $last = end($page);
        $next = $more && false !== $last ? $this->cursors->issueCatalogue($context, $last['position']) : null;

        return new CataloguePage(
            $this->presentation->hydrate($page, $query->locale, $account),
            min($total, $this->totalCap),
            $next,
            $query->locale,
            $total > $this->totalCap,
            $query->page,
            $this->totalCap,
        );
    }

    /** @param array<string,mixed> $row
     * @return array{int,string,string,string}
     */
    private function rank(array $row, CatalogueQuery $query): array
    {
        $uuid = (string) Identity::fromBytes((string) $row['public_uuid']);
        $kind = (string) $row['kind'];
        if ('relevance' === $query->sort && isset($row['native_rank'])) {
            return NativeSearchRank::position($row['native_rank'], $row);
        }
        if (null !== ($this->discovery['languages'] ?? null)) {
            return $this->groupedRank($row, $query, $uuid, $kind);
        }
        if (isset($row['discovery_rank'])) {
            return [(int) $row['discovery_rank'], '', $uuid, $kind];
        }
        if ('date' === $query->sort) {
            return $this->dateRank($row, $uuid, $kind);
        }
        $score = match ($query->sort) {
            'relevance' => (int) $row['score'],
            'popular' => (int) $row['popularity'],
            default => 0,
        };
        $order = 'random' === $query->sort ? hash(
            'sha256',
            'catalogue-random/1:' . $query->seed . ':' . $uuid . ':' . $kind,
        ) : (string) ($row['created_at'] ?? '');

        return [$score, $order, $uuid, $kind];
    }

    /** @param array<string,mixed> $row
     * @return array{int,string,string,string}
     */
    private function groupedRank(array $row, CatalogueQuery $query, string $uuid, string $kind): array
    {
        $language = strtolower(explode('-', (string) ($row['default_locale'] ?? ''))[0]);
        $tier = array_search($language, $this->discovery['languages'] ?? [], true);
        $group = ($row['discovery_upcoming'] ?? false ? 6 : 3) - (false === $tier ? 2 : $tier);
        $order = (string) ($row['created_at'] ?? '');
        if ('popular' === $query->sort) {
            $order = sprintf('%020d|', (int) $row['popularity']) . $order;
        }

        return [$group, $order, $uuid, $kind];
    }

    /** @param array<string,mixed> $row
     * @return array{int,string,string,string}
     */
    private function dateRank(array $row, string $uuid, string $kind): array
    {
        $order = $row['date_order'] ?? null;
        if (null === $order) {
            return [0, (string) ($row['created_at'] ?? ''), $uuid, $kind];
        }

        return [
            1,
            sprintf('%s.%06d|%s', gmdate('Y-m-d H:i:s', (int) $order[0]), (int) $order[1], (string) $order[2]),
            $uuid,
            $kind,
        ];
    }

    /** Authorized source witnesses is independent of the live ordering frontier.
     * @param array<string,mixed> $row
     * @param array{int,string,string,string} $position
     */
    private function appendSourceWitness(HashContext $hash, array $row, array $position, bool $capture): void
    {
        if ($capture) {
            hash_update(
                $hash,
                json_encode(
                    [$position, (string) $row['version'], $row['place_witness'] ?? null, $row['date_time'] ?? null],
                    JSON_THROW_ON_ERROR,
                ),
            );
        }
    }

    /** @param array{int,string,string,string} $position
     * @param array{int,string,string,string}|null $after
     * @param array{int,string,string,string}|null $worst Current retained page frontier, never a source/count filter
     */
    private function withinPage(array $position, ?array $after, ?array $worst, string $sort): bool
    {
        return (null === $after || self::compare($position, $after, $sort) > 0)
            && (null === $worst
                || self::compare(
                    $position,
                    $worst,
                    $sort,
                ) < 0);
    }

    /** @param array{int,string,string,string} $left
     * @param array{int,string,string,string} $right
     */
    private static function compare(array $left, array $right, string $sort): int
    {
        $dates = 'date' === $sort && 1 === $left[0] && 1 === $right[0];

        return (($right[0] <=> $left[0] ?: ($dates ? strcmp($left[1], $right[1]) : strcmp($right[1], $left[1])))
            ?: strcmp($left[2], $right[2])) ?: strcmp($left[3], $right[3]);
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function trim(array $rows, int $limit, string $sort): array
    {
        usort($rows, static function (array $left, array $right) use ($sort): int {
            return self::compare($left['position'], $right['position'], $sort);
        });

        return \array_slice($rows, 0, $limit);
    }

    public function related(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $relation,
        bool $incoming = false,
        string $locale = 'en',
        ?string $cursor = null,
        int $limit = 20,
    ): CataloguePage {
        if (!\in_array($relation, EventRelations::KINDS, true)) {
            throw new InvalidInput('relation.invalid_query');
        }
        $reader = clone $this;
        $reader->sectionContext = null;
        $reader->permutation = null;
        $reader->discovery = null;
        $reader->relation = ['source' => $id, 'kind' => $relation, 'incoming' => $incoming];

        return $reader->read(
            $actor,
            new CatalogueQuery(
                kind: 'content',
                sort: 'date',
                locale: $locale,
                pageSize: $limit,
                cursor: $cursor,
                type: EventType::KEY,
            ),
        );
    }

    public function relationChoices(
        AuthenticatedAccount $actor,
        Identity $source,
        CatalogueQuery $query,
    ): EventRelationChoices {
        if (null !== $query->type && EventType::KEY !== $query->type || null !== $query->schedules
            || null !== $query->context
            || null !== $query->similarTo) {
            throw new InvalidInput('relation.invalid_query');
        }
        $reader = clone $this;
        $reader->sectionContext = null;
        $reader->permutation = null;
        $reader->discovery = null;
        $reader->relation = ['source' => $source, 'kind' => null, 'incoming' => false];
        $query = $query->forKind('content');
        $reader->requireAvailable($query);

        return $this->display($actor, function () use ($reader, $actor, $source, $query): EventRelationChoices {
            [$version, $current, $complete] = $this->choiceState($actor, $source, $query->locale);

            return new EventRelationChoices($source, $version, $complete, $current, $reader->current($actor, $query));
        });
    }

    /** @return array{string,array<string,list<PublicationLink>>,bool} */
    private function choiceState(AuthenticatedAccount $actor, Identity $source, string $locale): array
    {
        $access = $this->publicationAccess;
        $account = $access->actor($actor);
        $row = $access->metadata($source, mainConsistency: $this->mainConsistency, registered: true);
        if (false === $row || !$access->readable($row, $account)) {
            throw new AuthorizationDenied($account, 'publication.read', $source, 'resource.not_found');
        }
        if (EventType::KEY !== $row['type_key']) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $access->requireAction($account, $row, $this->types->definition(EventType::KEY)->manageAction);
        $workflow = $this->eventRelationWorkflow;
        $workflow->requireSource($row, $account);
        [$current, $complete] = $workflow->view($row, $account, $locale);

        return [(string) $row['version'], $current, $complete];
    }

    public function occurrences(
        ?AuthenticatedAccount $actor,
        CatalogueQuery $selection,
        OccurrenceQuery $window,
    ): CatalogueOccurrencePage {
        $this->requireAvailable($selection);
        ViewerWindow::create(
            CivilDate::fromString($window->dateFrom),
            CivilDate::fromString($window->dateUntil),
            (new LocalTimeResolver())->timezone($window->timezone),
            $this->readLimits->maxWindowDays,
        );
        if (null !== $selection->page || null !== $selection->cursor || null !== $this->permutation
            || null !== $this->sectionContext) {
            throw new InvalidInput('catalogue.invalid_calendar_selection');
        }
        if (null !== $selection->type) {
            $this->types->definition($selection->type);
        }

        return $this->display($actor, function () use ($actor, $selection, $window): CatalogueOccurrencePage {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $this->requirePersonalOwner($selection, $account);
            $this->assureSearch($selection, $this->readFreshness->acquire());
            $attributes = null === $selection->attributes
                ? []
                : $this->types->queryAttributes(
                    (string) $selection->type,
                    $selection->attributes,
                );
            $similarity = $this->similarityScope($selection, $account, $access);
            $publisher = $this->publisherScope($selection, $account);
            $contextRoot = $this->contextScope($selection, $account, $access);
            $now = $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $context = [$selection->context(), $this->attributeContext($selection, $attributes)];
            if (null !== $publisher) {
                $context[] = ['publisher/1', $publisher['version']];
            }

            return $this->occurrenceProjection->read(
                $actor,
                $account,
                $this->candidates(
                    $selection,
                    $account,
                    $access,
                    $attributes,
                    $similarity,
                    false,
                    $now,
                    $publisher['id'] ?? null,
                    $contextRoot,
                ),
                $selection,
                $window,
                $context,
                $now,
                $similarity['version'] ?? null,
            );
        });
    }

    public function requireDiscovery(): void
    {
        $this->operationAvailability->require('discovery.read');
    }
}
