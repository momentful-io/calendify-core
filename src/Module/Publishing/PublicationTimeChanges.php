<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Calendify\Core\Shared\Time\TimeDataVersion;

/** Combined authored time and relation changes within the caller's locked publication. @internal
 * Time and relation edits share coupled temporal invariants and current row reloading.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PublicationTimeChanges
{
    public function __construct(
        private Persistence\PublicationQueries $publicationQueries,
        private EventRelationWorkflow $eventRelationWorkflow,
        private Membership\MembershipPolicy $membershipPolicy,
        private AuthoredRuleWorkflow $authoredRuleWorkflow,
        private Persistence\CollectionTimeQueries $collectionTimeQueries,
        private PublicationAccess $publicationAccess,
        private Time\CollectionTimeContext $collectionTimeContext,
        private StorageKeys $storageKeys,
        private Persistence\LocationQueries $locationQueries,
        private PublicationPeople $publicationPeople,
        private PublicationCategories $publicationCategories,
        private TypeRegistry $types,
    ) {}

    /** Final combined time/relation values are evaluated within the common object transaction.
     * @param array<string,mixed> $row
     *
     * @return array{bool,list<string>}
     */
    public function apply(
        AuthenticatedAccount $actor,
        array $row,
        AccountAuthority $account,
        EntryPatch|CollectionPatch $patch,
        bool $readable,
        bool $metadataChanged,
    ): array {
        $changes = $patch->values();
        $queries = $this->publicationQueries;
        $changed = false;
        $warnings = [];
        $timeChanged = false;
        if (isset($changes['time'])) {
            // Type validation sees the combined new object, rather than an intermediate field edit.
            $current = $metadataChanged ? $queries->metadata(Identity::fromBytes((string) $row['public_uuid']))
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                ) : $row;
            $timeChanged = $this->replaceTime(
                $actor,
                $current,
                $account,
                $changes['timeSeries'] ?? null,
                $changes['time'],
                $patch instanceof EntryPatch ? $patch->contextTimezone() : null,
                $readable,
            );
            $changed = $timeChanged;
        }
        if (isset($changes['relations'])) {
            $changed = $this->eventRelationWorkflow->replace($row, $account, $changes['relations']) || $changed;
        }
        if ($timeChanged && EventType::KEY === $row['type_key']) {
            $warnings = [...$warnings, ...$this->eventRelationWorkflow->timeWarnings((string) $row['id'])];
        }

        return [$changed, $warnings];
    }

    /** @param array<string,mixed> $row Current write-locked object, including any staged metadata changes. */
    private function replaceTime(
        AuthenticatedAccount $actor,
        array $row,
        AccountAuthority $account,
        ?Identity $series,
        FixedTimeDefinition|RelativeTimeDefinition|ContextTimeInput $time,
        ?string $contextTimezone = null,
        bool $readable = false,
    ): bool {
        if ('content' !== $row['kind']) {
            throw new InvalidInput('publication.content_required');
        }
        $time = !$time instanceof FixedTimeDefinition ? $this->resolveTimeContext(
            $time,
            $row,
            $account,
            $contextTimezone,
        ) : $time;
        $queries = $this->publicationQueries;
        $rules = $queries->rulesForEdit((string) $row['id']);
        $rule = $this->singleTimeRule($rules, $series, $time instanceof FixedTimeDefinition);
        $unchanged = isset($rule['temporal_digest'])
            && hash_equals(
                (string) $rule['temporal_digest'],
                $time->digest((new TimeDataVersion())->current()),
            );
        if (!$unchanged || !$readable) {
            $this->validateTime($actor, $row, $time);
            if ($time instanceof FixedTimeDefinition) {
                $this->membershipPolicy->requireRecurrenceForContent($row, $time->recurrence?->frequency);
            }
            if ($queries->hasOverrides((string) $rule['id'])) {
                throw new OperationFailed('time.authored_exceptions_require_resolution');
            }
        }
        // The shared workflow still checks time-data versions and supported stored parameters on a no-op.
        $this->authoredRuleWorkflow->replace($rule, $time);

        return !$unchanged;
    }

    /** @param array<string,mixed> $row */
    private function resolveTimeContext(
        RelativeTimeDefinition|ContextTimeInput $time,
        array $row,
        AccountAuthority $account,
        ?string $timezone,
    ): FixedTimeDefinition|RelativeTimeDefinition {
        $parentId = $this->collectionTimeQueries->parent((string) $row['id']);
        $parent = null === $parentId ? null : $this->publicationAccess->metadata($parentId);

        return $this->collectionTimeContext->resolveTime(
            $time,
            false === $parent ? null : $parent,
            $account,
            $timezone,
        );
    }

    /** @param list<array<string,mixed>> $rules
     * @return array<string,mixed>
     */
    private function singleTimeRule(array $rules, ?Identity $series, bool $absolute): array
    {
        $providers = $absolute ? [FixedRuleProvider::KEY, RecurrenceRuleProvider::KEY] : [RelativeRuleProvider::KEY];
        if (1 !== \count($rules) || null !== $series && $rules[0]['public_uuid'] !== $series->bytes()
            || !\in_array(
                $rules[0]['provider_key'],
                $providers,
                true,
            )) {
            throw new OperationFailed(
                $absolute ? 'time.single_fixed_series_required' : 'time.single_relative_series_required',
            );
        }

        return $rules[0];
    }

    /** @param array<string, mixed> $row */
    private function validateTime(
        AuthenticatedAccount $actor,
        array $row,
        FixedTimeDefinition|RelativeTimeDefinition $time,
    ): void {
        $publisher = $this->storageKeys->uuid(IdentityTable::Account, (string) $row['publisher_id'])
            ?? throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $payload = $this->publicationQueries->attributes((string) $row['id']);
        $text = $this->publicationQueries->defaultText((string) $row['id'], (string) $row['default_locale']);
        if (false === $text) {
            throw new OperationFailed('publication.default_text_missing');
        }
        $draft = new PublicationDraft(
            $publisher,
            (string) $row['type_key'],
            (string) $row['default_locale'],
            (string) $text['title'],
            (string) $row['slug'],
            $payload,
            (string) $row['visibility'],
            (string) $row['state'],
            $time,
            $text['summary'],
            $text['body'],
            new ContentDetails((string) $row['event_status'], $row['spoken_locale']),
            $row['website'],
            location: $this->locationQueries->forContent(
                (string) $row['id'],
                (string) $row['access_version'],
            )?->details,
            people: $this->publicationPeople->selection((string) $row['id']),
            categories: $this->publicationCategories->selection((string) $row['id']),
        );
        $this->types->validate($draft, $actor->id);
    }
}
