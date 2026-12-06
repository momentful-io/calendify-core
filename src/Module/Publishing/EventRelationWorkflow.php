<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Relation\EventRelations;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\Persistence\EventRelationQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Json\StrictJson;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Shared\Text\PublicationTexts;
use DomainException;

/** Current event-link policy and admitted navigation, not another content/ownership model.
 * The domain selection/time values, current admission, SQL and existing title DTO compose here.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class EventRelationWorkflow
{
    public function __construct(
        private EventRelationQueries $eventRelationQueries,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private PublicationQueries $publicationQueries,
        private TextQueries $textQueries,
        private InstallationGuard $installationGuard,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
    ) {}

    /** @param array<string,mixed> $source Already admitted source
     * @return array{array<string,list<PublicationLink>>,bool} Completeness is management-only metadata
     */
    public function view(array $source, ?AccountAuthority $account, string $locale): array
    {
        $relations = $this->eventRelationQueries->outgoing((string) $source['id']);
        if (\count($relations) > 200) {
            throw new OperationFailed(
                'relation.selection_limit',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $rows = $this->readable(array_column($relations, 'public_uuid'), $account);
        $views = $this->navigation($rows, $locale);
        $result = [];
        foreach ($relations as $relation) {
            if (isset($views[(string) $relation['to_id']])) {
                $result[(string) $relation['relation_key']][] = $views[(string) $relation['to_id']];
            }
        }

        return [$result, \count($rows) === \count(array_unique(array_column($relations, 'to_id')))];
    }

    /** @param list<string> $uuids Binary public UUIDs
     * @return list<array<string,mixed>>
     */
    private function readable(array $uuids, ?AccountAuthority $account): array
    {
        $rows = $this->publicationQueries->readMetadata(
            array_values(array_unique($uuids)),
            InheritanceScope::SamePublisher === $this->inheritanceScope,
            null !== $account,
        );

        return $this->publicationAccess->readableBatch($rows, $account);
    }

    /** @param list<array<string,mixed>> $rows Admitted targets only
     * @return array<string,PublicationLink>
     */
    private function navigation(array $rows, string $locale): array
    {
        $texts = [] === $rows ? [] : ($this->textQueries)->titles($rows, $locale);
        $views = [];
        foreach ($rows as $row) {
            [$fields, $languages] = (new PublicationTexts())->select(
                $texts['p' . $row['id']] ?? [],
                $locale,
                (string) $row['default_locale'],
            );
            $views[(string) $row['id']] = new PublicationLink(
                Identity::fromBytes((string) $row['public_uuid']),
                PublicationKind::from((string) $row['kind']),
                (string) $row['type_key'],
                $fields['title'],
                $languages['title'] ?? null,
            );
        }

        return $views;
    }

    /** @param array<string,mixed> $source Current write-locked source
     * @return bool Whether the relation set actually changed
     */
    public function replace(array $source, AccountAuthority $account, EventRelations $selection): bool
    {
        $this->requireSource($source, $account);
        $queries = $this->eventRelationQueries;
        $stored = $queries->outgoing((string) $source['id']);
        if (\count($stored) > 200) {
            throw new OperationFailed(
                'relation.selection_limit',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $wanted = [];
        foreach ($selection->targets as $targets) {
            foreach ($targets as $target) {
                $wanted[(string) $target] = $target->bytes();
            }
        }
        ksort($wanted, SORT_STRING);
        $targets = $this->readable(array_values($wanted), $account);
        if (\count($targets) !== \count($wanted)) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $this->requireTargets($source, $this->newTargets($selection, $stored, $targets), $account);
        $byUuid = [];
        foreach ($targets as $target) {
            $byUuid[(string) Identity::fromBytes((string) $target['public_uuid'])] = (string) $target['id'];
        }

        return $this->persist((string) $source['id'], $selection, $stored, $byUuid);
    }

    /** @param array<string,mixed> $source Current source; management remains separately required. */
    public function requireSource(array $source, AccountAuthority $account): void
    {
        if (EventType::KEY !== $source['type_key']) {
            throw new InvalidInput('relation.event_required');
        }
        $access = $this->publicationAccess;
        $access->requireAction($account, $source, 'event.link.edit');
        if (!($this->eventRelationQueries->eligibility([(string) $source['id']],
            $account->id,
        )[(string) $source['id']]['owned'] ?? false)) {
            throw new AuthorizationDenied(
                $account,
                'event.link.edit',
                Identity::fromBytes((string) $source['public_uuid']),
                'resource.not_found',
            );
        }
    }

    /** @param array<string,mixed> $source
     * @param list<array<string,mixed>> $targets Already admitted, not permission inherited from a collection
     */
    private function requireTargets(array $source, array $targets, AccountAuthority $account): void
    {
        if ([] === $targets) {
            return;
        }
        $queries = $this->eventRelationQueries;
        $eligibility = $queries->eligibility(array_map('strval', array_column($targets, 'id')), $account->id);
        $starts = $this->starts([(string) $source['id'], ...array_map('strval', array_column($targets, 'id'))]);
        foreach ($targets as $target) {
            if (EventType::KEY !== $target['type_key'] || (string) $target['id'] === (string) $source['id']) {
                throw new InvalidInput('relation.invalid_target');
            }
            $targetScope = $eligibility[(string) $target['id']];
            $sameMain = null !== $source['main_collection_id']
                && (string) $source['main_collection_id'] === $targetScope['main'];
            if (!$targetScope['owned'] && !$sameMain) {
                throw new AuthorizationDenied(
                    $account,
                    'event.link.edit',
                    Identity::fromBytes((string) $source['public_uuid']),
                    'resource.not_found',
                );
            }
            if (!$this->later($starts[(string) $source['id']], $starts[(string) $target['id']])) {
                throw new OperationFailed(
                    'relation.later_start_required',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'relation.later_start_required',
                );
            }
        }
    }

    /** @param list<string> $ids
     * @return array<string,array{OccurrenceTime,?string}>
     */
    private function starts(array $ids): array
    {
        $this->installationGuard->checkTemporal();
        $ids = array_values(array_unique($ids));
        $result = [];
        foreach (($this->eventRelationQueries)->starts($ids) as $row) {
            $id = (string) $row['content_id'];
            if (isset($result[$id])
                || !\in_array(
                    $row['provider_key'],
                    [FixedRuleProvider::KEY, RecurrenceRuleProvider::KEY],
                    true,
                )) {
                throw new OperationFailed(
                    'relation.single_absolute_start_required',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'relation.single_absolute_start_required',
                );
            }
            $result[$id] = [
                OccurrenceTime::fromColumns($row),
                null === $row['timezone'] ? null : (string) $row['timezone'],
            ];
        }
        if (\count($result) !== \count($ids)) {
            throw new OperationFailed(
                'relation.single_absolute_start_required',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'relation.single_absolute_start_required',
            );
        }

        return $result;
    }

    /** @param array{OccurrenceTime,?string} $source
     * @param array{OccurrenceTime,?string} $target
     */
    private function later(array $source, array $target): bool
    {
        return EventRelations::startsLater(
            $source[0],
            $target[0],
            'zoned' === $source[0]->shape ? $source[1] : $target[1],
        );
    }

    /** Later edits may retain an existing relation whose original order/scope has changed.
     * @param list<array<string,mixed>> $stored
     * @param list<array<string,mixed>> $targets
     *
     * @return list<array<string,mixed>>
     */
    private function newTargets(EventRelations $selection, array $stored, array $targets): array
    {
        $known = [];
        foreach ($stored as $row) {
            $known[$row['relation_key'] . '|' . Identity::fromBytes((string) $row['public_uuid'])] = true;
        }
        $new = [];
        foreach ($selection->targets as $kind => $values) {
            foreach ($values as $id) {
                if (!isset($known[$kind . '|' . $id])) {
                    $new[(string) $id] = true;
                }
            }
        }

        return array_values(
            array_filter(
                $targets,
                static fn(array $row): bool => isset($new[(string) Identity::fromBytes((string) $row['public_uuid'])]),
            ),
        );
    }

    /** @param list<array<string,mixed>> $stored
     * @param array<string,string> $byUuid
     */
    private function persist(string $source, EventRelations $selection, array $stored, array $byUuid): bool
    {
        $queries = $this->eventRelationQueries;
        $changed = false;
        foreach ($selection->targets as $kind => $values) {
            $ids = array_map(static fn(Identity $id): string => $byUuid[(string) $id], $values);
            $existing = array_values(
                array_filter($stored, static fn(array $row): bool => $row['relation_key'] === $kind),
            );
            foreach ($existing as $row) {
                if (!(new StrictJson())->equivalent((string) $row['settings'], EventRelations::settings($kind))) {
                    throw new OperationFailed(
                        'relation.settings_unavailable',
                        failureKind: FailureKind::Unavailable,
                        failureCode: 'capability.unavailable',
                    );
                }
            }
            if (array_map('strval', array_column($existing, 'to_id')) !== $ids) {
                $queries->replace($source, $kind, $ids, EventRelations::settings($kind));
                $changed = true;
            }
        }

        return $changed;
    }

    /** Navigation capability only; never substitutes for the actual write admission.
     * @param array<string,mixed> $source
     */
    public function canEdit(array $source, AccountAuthority $account): bool
    {
        return EventType::KEY === $source['type_key']
            && $this->actionAccess->allows(
                $account,
                'event.link.edit',
                (string) $source['publisher_id'],
                (string) $source['id'],
            )
            && ($this->eventRelationQueries->eligibility([(string) $source['id']],
                $account->id,
            )[(string) $source['id']]['owned'] ?? false);
    }

    /** Subsequent time edits retain relations. Safe codes disclose no target/source details.
     * @return list<string>
     */
    public function timeWarnings(string $content): array
    {
        return $this->timeWarningsFor([$content])[$content] ?? [];
    }

    /** One incident/rule frontier after all changed definitions in an atomic import.
     * @param list<string> $contents
     *
     * @return array<string,list<string>> Warnings only; no related private identity or text
     */
    public function timeWarningsFor(array $contents): array
    {
        $contents = array_values(array_unique($contents));
        $relations = $this->eventRelationQueries->incident($contents);
        if ([] === $relations) {
            return [];
        }
        if (\count($relations) > 1000) {
            return array_fill_keys($contents, ['relation.time_order_unverified']);
        }
        try {
            $starts = $this->starts(
                array_merge(
                    array_map('strval', array_column($relations, 'from_id')),
                    array_map('strval', array_column($relations, 'to_id')),
                ),
            );
        } catch (DomainException $failure) {
            if ('relation.single_absolute_start_required' !== $failure->getMessage()) {
                throw $failure;
            }

            return array_fill_keys($contents, ['relation.time_order_unverified']);
        }
        $warnings = [];
        $changed = array_fill_keys($contents, true);
        foreach ($relations as $relation) {
            if (!$this->later($starts[(string) $relation['from_id']], $starts[(string) $relation['to_id']])) {
                foreach ([(string) $relation['from_id'], (string) $relation['to_id']] as $content) {
                    if (isset($changed[$content])) {
                        $warnings[$content] = ['relation.time_order_changed'];
                    }
                }
            }
        }

        return $warnings;
    }
}
