<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutline;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutlineItem;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutlineQuery;
use Calendify\Core\Api\Publishing\ProgrammeReaderInterface;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarHydration;
use Calendify\Core\Module\Calendar\Page\CalendarPublishers;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Persistence\TitleSearchQueries;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentsUnavailable;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Read\SearchDocumentRecovery;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Paging\NativeScore;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Time\TimeDataVersion;
use InvalidArgumentException;
use LogicException;

/**
 * Undated authored outline: current graph/policy, bounded definitions, common display hydration.
 * Explicit collaborators keep this one query cohesive without inventing occurrences or stored state.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ProgrammeReader implements ProgrammeReaderInterface
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private TypeRegistry $types,
        private RuleRegistry $providers,
        private SignedReadCursor $cursors,
        private TransactionManager $transactionManager,
        private SearchDocumentRecovery $searchDocumentRecovery,
        private PublicationAccess $publicationAccess,
        private ReadFreshness $readFreshness,
        private SelectionQueries $selectionQueries,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private PublicationFilterMetadata $publicationFilterMetadata,
        private OperationAvailability $operationAvailability,
        private CollectionDiscovery $collectionDiscoveryForAnchored,
        private TitleSearchQueries $titleSearchQueries,
        private CalendarHydration $calendarHydration,
        private RoleGrants $roleGrants,
        private OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private PublisherAccess $publisherAccess,
        private PublisherQueries $publisherQueries,
        private RuleQueries $ruleQueries,
    ) {}

    public function read(
        ?AuthenticatedAccount $actor,
        Identity $programme,
        ProgrammeOutlineQuery $query = new ProgrammeOutlineQuery(),
    ): ProgrammeOutline {
        if ('' !== $query->text) {
            $this->operationAvailability->require('content.search');
        }
        $continuation = null === $query->cursor ? null : $this->cursors->decodeProgramme($query->cursor);
        $after = null === $continuation ? null : $this->position($continuation[1]);

        for ($attempt = 0; ; ++$attempt) {
            try {
                return $this->transactionManager->read(
                    fn(): ProgrammeOutline => $this->current($actor, $programme, $query, $continuation, $after),
                );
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

    /** @param array<mixed> $position
     * @return list<int|string>
     */
    private function position(array $position): array
    {
        $rank = null;
        if (8 === \count($position) && array_is_list($position)) {
            $rank = array_shift($position);
            if (\is_string($rank) && preg_match('/\Anative\/2-desc:[a-f0-9]{16}\z/', $rank)) {
                NativeScore::value('native/2:' . strtr(substr($rank, 14), '0123456789abcdef', 'fedcba9876543210'));
            } elseif (!\is_int($rank) || $rank > 0 || \PHP_INT_MIN === $rank) {
                throw new OperationFailed(
                    'cursor.invalid',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'request.invalid',
                );
            }
        }
        $order = $this->chronologicalPosition($position);

        return null === $rank ? $order : array_merge([$rank], $order);
    }

    /** Closed signed seven-field tuple: linear shape checks have one rejection outcome.
     * Keeping these checks together avoids per-field validation services.
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     *
     * @param array<mixed> $position
     *
     * @return list<int|string>
     */
    private function chronologicalPosition(array $position): array
    {
        if (!array_is_list($position) || 7 !== \count($position) || !\is_int($position[0])
            || !\in_array(
                $position[0],
                [0, 1],
                true,
            )
            || !\is_int($position[1])
            || $position[1] < 0
            || $position[1] > 19327352824
            || !\is_string($position[2])
            || ('' !== $position[2]
                && !preg_match(
                    '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\\.[0-9]{6}\z/',
                    $position[2],
                ))
            || !\is_int($position[3])
            || !\is_string($position[4])
            || !\is_string($position[5])
            || !\is_string($position[6])
            || \strlen($position[6]) > 1024) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
        try {
            Identity::fromString($position[4]);
            if ('' !== $position[5]) {
                Identity::fromString($position[5]);
            }
            PlacementPath::fromString($position[6]);
        } catch (InvalidArgumentException) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }

        return $position;
    }

    /** @param array{string,array<mixed>}|null $continuation
     * @param list<int|string>|null $after
     */
    private function current(
        ?AuthenticatedAccount $actor,
        Identity $programme,
        ProgrammeOutlineQuery $query,
        ?array $continuation,
        ?array $after,
    ): ProgrammeOutline {
        $access = $this->publicationAccess;
        $account = $access->actor($actor);
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $root = $this->root($access, $programme, $account, $scope);
        $policy = $this->readFreshness->acquire()->view();
        if ('' !== $query->text) {
            $policy = $policy->forSearch();
        }
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            sourceContext: PaginationPolicy::StrictRestart === $policy->pagination,
            policies: $policy,
        );
        $context->bind($actor, $account);
        $owners = ['p' . $root['id'] => $root];
        $leaves = [];
        foreach (($this->collectionDiscoveryForAnchored)->fromRoot($root, $account, $scope, $context) as $batch) {
            foreach ($batch as $leaf) {
                $leaves[] = $leaf;
                $owners['p' . $leaf['id']] = $leaf;
            }
        }
        [$leaves, $ranks, $options] = $this->selection($leaves, $query, $context);
        $definitions = $this->definitions(array_values($owners), $context);
        $candidates = $this->candidates($leaves, $definitions, $ranks);
        $publishers = new CalendarPublishers(
            roleGrants: $this->roleGrants,
            publisherAccess: $this->publisherAccess,
            publisherQueries: $this->publisherQueries,
        );
        $publishers->prepare($context);
        $digest = $this->digest($programme, $query, $context);
        if (null !== $continuation && !hash_equals($continuation[0], $digest)) {
            throw new OperationFailed('cursor.restart_required');
        }

        return $this->page($root, $candidates, $query, $publishers, $digest, $after, $context, $options);
    }

    /** @return array<string,mixed> */
    private function root(
        PublicationAccess $access,
        Identity $programme,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
    ): array {
        $root = $access->metadata($programme);
        if (false === $root) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $access->requireCollection($root, $account, $scope);
        if (!($this->types->find((string) $root['type_key'])?->describe()->personallyStartable ?? false)) {
            throw new OperationFailed('programme.not_startable');
        }

        return $root;
    }

    /** @param list<array<string,mixed>> $leaves Current independently authorized content placements
     * @return array{list<array<string,mixed>>,?array<string,int|string>,array<string,list<array{id:string,label:string}>>}
     */
    private function selection(array $leaves, ProgrammeOutlineQuery $query, CalendarReadContext $context): array
    {
        if ([] === $query->selectionValues()) {
            return [$leaves, null, []];
        }
        $owners = [];
        foreach ($leaves as $leaf) {
            $owners['p' . $leaf['id']] = $leaf;
        }
        $matches = [];
        $options = ['categories' => [], 'locations' => []];
        $scores = $this->titleScores($owners, $query->text);
        foreach (array_chunk($owners, 100, true) as $batch) {
            $matches += $this->selectionBatch(array_values($batch), $query, $context, $options, $scores);
        }
        $resultOptions = [];
        foreach ($options as $key => $choices) {
            uasort($choices, static fn(array $a, array $b): int => [$a['label'], $a['id']] <=> [$b['label'], $b['id']]);
            $resultOptions[$key] = array_values($choices);
        }
        $ranked = 'popular' === $query->sort || ('relevance' === $query->sort && '' !== $query->text);

        return [
            array_values(array_filter($leaves, static fn(array $leaf): bool => isset($matches['p' . $leaf['id']]))),
            $ranked ? $matches : null,
            $query->filters->options ? $resultOptions : [],
        ];
    }

    /** @param array<string,array<string,mixed>> $owners Complete admitted publication selection
     * @return array<string,float>
     */
    private function titleScores(array $owners, string $text): array
    {
        return '' === $text
            ? []
            : ($this->titleSearchQueries)->publications(
                array_map(static fn(array $owner): string => (string) $owner['id'], array_values($owners)),
                $text,
            );
    }

    /** @param list<array<string,mixed>> $owners At most 100 admitted content rows; no invented occurrence
     * @param array<string,array<array-key,array{id:string,label:string}>> $options
     * @param array<string,float> $scores Native scores from the complete admitted selection
     *
     * @return array<string,int|string> Matching publication keys and nonnegative ranks
     */
    private function selectionBatch(
        array $owners,
        ProgrammeOutlineQuery $query,
        CalendarReadContext $context,
        array &$options,
        array $scores,
    ): array {
        [$counts, $categories, $places] = $this->selectionMetadata($owners, $query);
        $matches = [];
        foreach ($owners as $owner) {
            $key = 'p' . $owner['id'];
            $assigned = [];
            foreach ($categories[(string) $owner['id']] ?? [] as $category) {
                $id = (string) $category->id;
                $assigned[] = $id;
                $options['categories'][$id] = ['id' => $id, 'label' => $category->details->labelFor($query->locale)];
                $context->append(
                    'outline-category',
                    [$key, $id, $category->version, $options['categories'][$id]['label']],
                );
            }
            $place = $places[$key] ?? null;
            if (null !== $place) {
                $options['locations'][$place['id']] = $place;
                $context->append('outline-location', [$key, $place]);
            }
            $hits = $scores[$key] ?? 0.;
            if (!$this->matchesCriteria($query, $hits, $assigned, $place['id'] ?? null)) {
                continue;
            }
            $rank = match ($query->sort) {
                'popular' => $counts[$key] ?? 0,
                'relevance' => NativeScore::key($hits),
                default => 0,
            };
            $matches[$key] = $rank;
            $context->append('outline-rank', [$key, $rank]);
        }

        return $matches;
    }

    /** @param list<array<string,mixed>> $owners
     * @return array{array<string,int>,array<string,list<Category>>,array<string,array{id:string,label:string}|null>}
     */
    private function selectionMetadata(array $owners, ProgrammeOutlineQuery $query): array
    {
        $ids = array_map(static fn(array $row): string => (string) $row['id'], $owners);
        $filters = $query->filters;
        $counts = 'popular' === $query->sort ? ($this->selectionQueries)->popularity($ids) : [];
        $categories = $filters->options || [] !== $filters->categories
            ? ($this->publicationCategoryQueries)->forPublications($owners) : [];
        $places = [];
        if ($filters->options || [] !== $filters->locations) {
            foreach (($this->publicationFilterMetadata)->metadata($ids) as $row) {
                $places['p' . $row['id']] = null === $row['room_uuid']
                    ? null
                    : [
                        'id' => (string) Identity::fromBytes(
                            (string) $row['room_uuid'],
                        ),
                        'label' => (string) $row['room_label'],
                    ];
            }
        }

        return [$counts, $categories, $places];
    }

    /** OR within a criterion, AND between criteria; no absent metadata can match an explicit choice.
     * @param list<string> $categories
     */
    private function matchesCriteria(
        ProgrammeOutlineQuery $query,
        float $hits,
        array $categories,
        ?string $location,
    ): bool {
        return ('' === $query->text || $hits > 0)
            && ([] === $query->filters->categories || [] !== array_intersect($categories, $query->filters->categories))
            && ([] === $query->filters->locations || \in_array($location, $query->filters->locations, true));
    }

    /** @param list<array<string,mixed>> $owners
     * @return array<string,list<array{RuleInput,list<OccurrenceException>,bool}>>
     */
    private function definitions(array $owners, CalendarReadContext $context): array
    {
        $result = [];
        /** @param list<OccurrenceException> $exceptions */
        $record = static function (RuleInput $rule, array $exceptions, bool $available) use (&$result, $context): void {
            /* @var list<OccurrenceException> $exceptions Validated capture callback contract. */
            $context->append('outline-rule', [
                (string) $rule->content,
                (string) $rule->series,
                $rule->provider,
                $rule->fields,
                $rule->parameters,
                array_map(static fn(OccurrenceException $exception): array => $exception->temporalInputs(), $exceptions),
            ]);
            $result[(string) $rule->content][] = [$rule, array_values($exceptions), $available];
        };
        $capture = new AuthoredRuleDefinitions(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $this->seriesEvaluator,
            ruleQueries: $this->ruleQueries,
        );
        foreach (
            array_chunk(
                array_values(array_filter($owners, static fn(array $owner): bool => 'content' === $owner['kind'])),
                500,
            ) as $batch
        ) {
            $prepared = $capture->capture(
                $batch,
                (new TimeDataVersion())->current(),
                semanticContext: false,
                unavailable: static fn(RuleInput $rule, array $exceptions) => $record($rule, $exceptions, false),
            );
            foreach ($prepared as $rules) {
                foreach ($rules as $definition) {
                    $record($definition->rule, $definition->exceptions, true);
                }
            }
        }

        return $result;
    }

    /** @param list<array<string,mixed>> $leaves
     * @param array<string,list<array{RuleInput,list<OccurrenceException>,bool}>> $definitions
     * @param array<string,int|string>|null $ranks
     *
     * @return list<array{order:list<int|string>,leaf:array<string,mixed>,series:?Identity,day:?int,clock:?string,shape:?string,dependent:bool}>
     */
    private function candidates(array $leaves, array $definitions, ?array $ranks = null): array
    {
        $result = [];
        $units = $this->providers->relativeUnitReaders();
        foreach ($leaves as $leaf) {
            $content = (string) Identity::fromBytes((string) $leaf['public_uuid']);
            foreach ($definitions[$content] ?? [[null, [], false]] as [$rule, $exceptions, $available]) {
                [$day, $clock, $shape, $dependent] = $this->hint($rule, $exceptions, $available, $leaf, $units);
                $series = $rule?->series;
                $order = [
                    null === $day ? 1 : 0,
                    $day ?? 0,
                    $clock ?? '',
                    (int) $leaf['membership_position'],
                    $content,
                    (string) ($series ?? ''),
                    (string) $leaf['placement_path'],
                ];
                if (null !== $ranks) {
                    $rank = $ranks['p' . $leaf['id']];
                    array_unshift(
                        $order,
                        \is_int($rank)
                            ? -$rank
                            : 'native/2-desc:' . strtr(
                                substr($rank, 9),
                                '0123456789abcdef',
                                'fedcba9876543210',
                            ),
                    );
                }
                $result[] = [
                    'order' => $order,
                    'leaf' => $leaf,
                    'series' => $series,
                    'day' => $day,
                    'clock' => $clock,
                    'shape' => $shape,
                    'dependent' => $dependent,
                ];
            }
        }
        usort($result, static function (array $left, array $right): int {
            return $left['order'] <=> $right['order'];
        });

        return $result;
    }

    /** @param list<OccurrenceException> $exceptions
     * @param array<string,mixed> $leaf
     * @param array<string,true> $units
     *
     * @return array{?int,?string,?string,bool}
     */
    private function hint(?RuleInput $rule, array $exceptions, bool $available, array $leaf, array $units): array
    {
        $day = $clock = $shape = null;
        $dependent = 0 !== (int) $leaf['composed_seconds'] || [] !== $exceptions;
        if ($available && null !== $rule && isset($units[$rule->provider]) && 'relative' === $rule->fields['shape']
            && [] === $exceptions) {
            $data = json_decode($rule->parameters, true, 16, \JSON_THROW_ON_ERROR)['data'];
            $day = (int) $leaf['composed_days'] + (int) $rule->fields['offset_days'] + 1;
            $shape = $data['shape'];
            $clock = $dependent ? null : ($data['clock'] ?? null);
        }

        return [$day, $clock, $shape, $dependent];
    }

    private function digest(Identity $programme, ProgrammeOutlineQuery $query, CalendarReadContext $context): string
    {
        $binding = $context->cursorContext($context->policies->pagination ?? PaginationPolicy::LiveKeyset);
        $binding->append(
            'programme-outline/3-native-convenience',
            [(string) $programme, strtolower($query->locale), $query->pageSize, $this->providers->preparationVersions()],
        );
        if ([] !== $query->selectionValues()) {
            $binding->append('outline-selection-query', [$query->selectionValues()]);
        }
        if ('' !== $query->text) {
            $binding->append('native-expression/2-single-positive', []);
        }
        $descriptors = [];
        foreach ($this->types->definitions() as $definition) {
            $descriptors[$definition->key] = [
                $definition->kind->value,
                $definition->payloadSchema,
                $definition->contractVersion,
            ];
        }
        ksort($descriptors, \SORT_STRING);
        $binding->append('installed-types', [$descriptors]);

        return $binding->digest();
    }

    /** @param array<string,mixed> $root
     * @param list<array{order:list<int|string>,leaf:array<string,mixed>,series:?Identity,day:?int,clock:?string,shape:?string,dependent:bool}> $candidates
     * @param list<int|string>|null $after
     * @param array<string,list<array{id:string,label:string}>> $options
     */
    private function page(
        array $root,
        array $candidates,
        ProgrammeOutlineQuery $query,
        CalendarPublishers $publishers,
        string $digest,
        ?array $after,
        CalendarReadContext $context,
        array $options,
    ): ProgrammeOutline {
        $selected = [];
        foreach ($candidates as $candidate) {
            if (null === $after || $candidate['order'] > $after) {
                $selected[] = $candidate;
                if (\count($selected) > $query->pageSize) {
                    break;
                }
            }
        }
        $more = \count($selected) > $query->pageSize;
        $selected = \array_slice($selected, 0, $query->pageSize);
        $pageOwners = ['p' . $root['id'] => $root];
        foreach ($selected as $item) {
            $pageOwners['p' . $item['leaf']['id']] = $item['leaf'];
        }
        $display = $this->calendarHydration->summaries(
            array_values($pageOwners),
            $publishers,
            $query->locale,
            $query->representation,
            (string) $root['id'],
        );
        $items = [];
        foreach ($selected as $item) {
            $leaf = $item['leaf'];
            $view = new ProgrammeOutlineItem(
                $display['p' . $leaf['id']], (string) $leaf['placement_path'], $item['series'],
                $item['day'], $item['clock'], $item['shape'], (int) $leaf['composed_seconds'], $item['dependent'],
            );
            $items[] = $view;
        }
        $next = $more ? $this->cursors->issueProgramme($digest, $selected[\count($selected) - 1]['order']) : null;

        return new ProgrammeOutline(
            $display['p' . $root['id']],
            (string) $root['visibility'],
            $display['p' . $root['id']]->subscriberCount ?? 0,
            $items,
            $next,
            strtolower($query->locale),
            $context->policies ?? throw new LogicException('reader.missing_policy'),
            $options,
        );
    }
}
