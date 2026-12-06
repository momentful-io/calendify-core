<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Module\Calendar\Fixed\RelativeMembershipCandidates;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Read\CollectionReadMembers;
use Calendify\Core\Module\Calendar\Read\CollectionTimeInputs;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Doctrine\DBAL\Connection;

/** Share current publication admission and graph capture once per distinct owner and root.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PersonalGraphDiscovery
{
    public function __construct(
        private Connection $connection,
        private PersonalSourceQueries $personalSourceQueries,
        private PublicationAccess $publicationAccess,
        private PublicationReadRows $publicationReadRowsForCompact,
        private CalendarMemberships $calendarMembershipsForCompact,
    ) {}

    /** @return array{array<string, array<string, mixed>>, array<string, true>, array<string, PersonalRunSource>, array<string, array<string, array<string, mixed>>>, array<string, string>,list<string>} */
    public function capture(
        PersonalSourceSnapshot $source,
        PersonalIgnoreSet $ignores,
        CalendarReadContext $context,
        bool $deferFixedFollows = false,
        ?RelativeMembershipCandidates $relative = null,
    ): array {
        $scope = $source->scope;
        $metadata = $this->metadata($source, $scope, $context);
        [$follows, $runs, $roots] = $this->roots($source, $metadata, $ignores, $context);
        $this->requireAvailableRoots($roots);
        $deferred = $deferFixedFollows ? $follows : [];
        foreach ($runs as $run) {
            unset($deferred['p' . $run->collectionKey]);
        }
        $deferred = array_map(static fn(string $key): string => (string) $roots[$key]['id'], array_keys($deferred));
        [$graphs, $time] = $this->graphs($roots, $runs, $source->owner, $scope, $context, $deferred, $relative);

        return [$metadata, $follows, $runs, $graphs, $time, $deferred];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function metadata(
        PersonalSourceSnapshot $source,
        PublicationReadScope $scope,
        CalendarReadContext $context,
    ): array {
        $ids = [];
        foreach ($source->selections as $selection) {
            $ids['p' . $selection->publicationKey] = $selection->publicationKey;
        }
        foreach ($source->runs as $run) {
            $ids['p' . $run->collectionKey] = $run->collectionKey;
        }
        $metadata = [];
        $access = $this->publicationAccess;
        foreach (array_chunk(array_values($ids), 500) as $batch) {
            $rows = $this->publicationReadRowsForCompact->load($batch);
            foreach ($access->readableBatch($rows, $source->owner, $scope) as $row) {
                $scope->recordContext($row, $context, true);
                $profile = $context->streamProfile;
                if (null === $profile
                    || ('collection' === $row['kind'] ? $profile->collection(
                        (string) $row['type_key'],
                    ) : $profile->content((string) $row['type_key']))) {
                    $metadata['p' . $row['id']] = $row;
                }
            }
        }

        return $metadata;
    }

    /**
     * @param array<string, array<string, mixed>> $metadata
     *
     * @return array{array<string, true>, array<string, PersonalRunSource>, array<string, array<string, mixed>>}
     */
    private function roots(
        PersonalSourceSnapshot $source,
        array $metadata,
        PersonalIgnoreSet $ignores,
        CalendarReadContext $context,
    ): array {
        $follows = [];
        $runs = [];
        $roots = [];
        foreach ($source->selections as $selection) {
            $key = 'p' . $selection->publicationKey;
            if ('follow' === $selection->kind && isset($metadata[$key])
                && !$ignores->publication(
                    $selection->target->publication,
                )) {
                $follows[$key] = true;
                $roots[$key] = $metadata[$key];
            }
        }
        foreach ($source->runs as $run) {
            if ($context->capturesSource()) {
                $context->append(
                    'personal-run',
                    [(string) $run->id, (string) $run->collection, (string) $run->anchor, $run->timezone],
                );
            }
            $key = 'p' . $run->collectionKey;
            if (isset($metadata[$key]) && !$ignores->publication($run->collection)) {
                $runs['r' . $run->key] = $run;
                $roots[$key] = $metadata[$key];
            }
        }

        return [$follows, $runs, $roots];
    }

    /** @param array<string,array<string,mixed>> $roots Current authorized roots only. */
    private function requireAvailableRoots(array $roots): void
    {
        if ([] === $roots) {
            return;
        }
        $ids = array_map(static fn(array $row): string => (string) $row['id'], array_values($roots));
        if (false !== $this->personalSourceQueries->unavailableRoot($ids)) {
            throw new OperationFailed(
                'installation.read_freshness_maintenance',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
    }

    /**
     * @param array<string, array<string, mixed>> $roots
     * @param array<string, PersonalRunSource> $runs
     * @param list<string> $deferred
     *
     * @return array{array<string, array<string, array<string, mixed>>>, array<string, string>}
     */
    private function graphs(
        array $roots,
        array $runs,
        AccountAuthority $owner,
        PublicationReadScope $scope,
        CalendarReadContext $context,
        array $deferred = [],
        ?RelativeMembershipCandidates $relative = null,
    ): array {
        $graphs = [];
        $timeRoots = [];
        foreach ($runs as $run) {
            $timeRoots['p' . $run->collectionKey] = true;
        }
        $time = [];
        $members = new CollectionReadMembers(
            connection: $this->connection,
            publicationAccess: $this->publicationAccess,
            calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
            deferred: $deferred,
            relative: $relative,
        );
        $members->load(array_map(static fn(array $root): string => (string) $root['id'], array_values($roots)));
        $members->expand($owner, $scope);
        $discovery = new CollectionDiscovery(
            connection: $this->connection,
            publicationAccess: $this->publicationAccess,
            compact: true,
            anchored: true,
            preloaded: $members,
        );
        foreach ($roots as $key => $root) {
            $graphs[$key] = [];
            $inputs = isset($timeRoots[$key]) && $context->capturesSource() ? new CollectionTimeInputs() : null;
            foreach ($discovery->fromRoot($root, $owner, $scope, $context, $inputs) as $rows) {
                foreach ($rows as $row) {
                    $path = (string) $row['placement_path'];
                    if (isset($graphs[$key][$path])) {
                        throw new OperationFailed('reader.duplicate_placement_path');
                    }
                    $graphs[$key][$path] = $row;
                }
            }
            if (null !== $inputs) {
                $time[$key] = $inputs->digest();
            }
        }

        return [$graphs, $time];
    }
}
