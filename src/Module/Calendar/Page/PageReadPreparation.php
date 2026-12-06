<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;

/** Validate current query, type and publisher context before calendar or personal hydration.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PageReadPreparation
{
    public function __construct(
        private TypeRegistry $types,
        private ReadFreshness $readFreshness,
        private RoleGrants $roleGrants,
        private PublisherAccess $publisherAccess,
        private PublisherQueries $publisherQueries,
    ) {}

    /** @return array{CalendarPublishers,string} */
    public function history(
        CalendarReadSnapshot $snapshot,
        OccurrenceHistoryQuery $query,
        ?OccurrenceContinuation $continuation,
        Identity $collection,
    ): array {
        $policy = ($snapshot->context->policies ?? $this->readFreshness->acquire()->view())->pagination;
        $publishers = new CalendarPublishers(
            roleGrants: $this->roleGrants,
            publisherAccess: $this->publisherAccess,
            publisherQueries: $this->publisherQueries,
        );
        $publishers->prepare($snapshot->context);
        $context = $snapshot->context->cursorContext($policy);
        $context->append('query', [
            'calendar-history/1',
            'viewer-start-desc/1',
            (string) $collection,
            $query->asOf,
            $query->timezone,
            strtolower($query->locale),
            $query->pageSize,
            $query->filters->valuesForQuery(),
        ]);
        if (PublicationReadShape::Full !== $query->representation) {
            $context->append('read-shape', [$query->representation->value]);
        }
        $this->installedTypes($context);
        $digest = $context->digest();
        if (null !== $continuation && !hash_equals($digest, $continuation->context)) {
            throw new OperationFailed('cursor.restart_required');
        }

        return [$publishers, $digest];
    }

    /**
     * @param list<string> $scope Core-owned root identities, empty for an owner-bound personal read
     *
     * @return array{CalendarPublishers,string}
     */
    public function prepare(
        CalendarReadSnapshot $snapshot,
        OccurrenceQuery $query,
        ViewerWindow $window,
        ?OccurrenceContinuation $continuation,
        string $kind,
        array $scope,
    ): array {
        $effective = $snapshot->context->policies;
        $policy = (null === $effective ? ($this->readFreshness)->acquire()->view() : $effective)->pagination;
        $publishers = new CalendarPublishers(
            roleGrants: $this->roleGrants,
            publisherAccess: $this->publisherAccess,
            publisherQueries: $this->publisherQueries,
        );
        $publishers->prepare($snapshot->context);
        $context = $snapshot->context->cursorContext($policy);
        $context->append('query', [
            $kind,
            'viewer-start/1',
            ...$scope,
            $query->dateFrom,
            $query->dateUntil,
            $window->zone->getName(),
            strtolower($query->locale),
            $query->pageSize,
            $window->utcFrom->format('Y-m-d H:i:s.u'),
            $window->utcUntil->format('Y-m-d H:i:s.u'),
        ]);
        if ([] !== $query->selectionValues()) {
            $context->append('filters', [$query->selectionValues()]);
        }
        if ('' !== $query->text) {
            $context->append('native-expression/2-single-positive', []);
        }
        $this->installedTypes($context);
        $digest = $context->digest();
        if (null !== $continuation && !hash_equals($digest, $continuation->context)) {
            throw new OperationFailed('cursor.restart_required');
        }

        return [$publishers, $digest];
    }

    private function installedTypes(CalendarReadContext $context): void
    {
        $descriptors = [];
        foreach ($this->types->definitions() as $definition) {
            $descriptors[$definition->key] = [
                $definition->kind->value,
                $definition->payloadSchema,
                $definition->contractVersion,
            ];
        }
        ksort($descriptors, \SORT_STRING);
        foreach ($descriptors as $key => $descriptor) {
            $context->append('installed-type', [$key, $descriptor]);
        }
    }
}
