<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRulePlan;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Module\Publishing\CandidateChanges;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationChangeMaintenance;
use Calendify\Core\Shared\Json\PayloadValidator;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/** Maintain authored rules, dependent read metadata and common periods atomically.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class AuthoredRuleWorkflow
{
    public function __construct(
        private Connection $connection,
        private RuleQueries $ruleQueries,
        private PublicationChangeMaintenance $classificationMaintenance,
        private CandidateChanges $candidateChangeCapture,
        private CollectionPeriods $collectionPeriods,
    ) {}

    public function insert(
        string $content,
        FixedTimeDefinition|RelativeTimeDefinition $time,
        ?Identity $id = null,
        bool $newContent = false,
    ): void {
        $this->requireTransaction();
        $this->validateRecurrence($time);
        $version = (new TimeDataVersion())->current();
        if ($this->ruleQueries->insertTimeVersion() !== $version
            || ($time instanceof FixedTimeDefinition && $time->sourceTimeVersion() !== $version)) {
            throw new OperationFailed(
                'time.data_upgrade_required',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $this->ruleQueries->insertAuthoredRule($time, $id, $content, $version);
        // A newly inserted publication has no incoming memberships or prior preparation.
        // A later attachment performs the ordinary parent invalidation and period maintenance.
        if ($newContent) {
            return;
        }
        $this->classificationMaintenance->invalidate([$content]);
        $this->collectionPeriods->changed([$content]);
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
    }

    private function validateRecurrence(FixedTimeDefinition|RelativeTimeDefinition $time): void
    {
        if ($time instanceof FixedTimeDefinition && null !== $time->recurrence) {
            RecurrenceRulePlan::fromFields(
                $time->columns() + [
                    'calendar_key' => 'gregorian',
                    'variant_key' => 'default',
                    'offset_days' => null,
                    'duration_seconds' => null,
                ],
            );
        }
    }

    /** Change one admitted definition without changing its series or exact selections.
     * @param array<string,mixed> $rule current metadata under the caller's publication/version lock
     */
    public function replace(array $rule, FixedTimeDefinition|RelativeTimeDefinition $time): void
    {
        $this->requireTransaction();
        $this->validateRecurrence($time);
        $version = (new TimeDataVersion())->current();
        if ($this->ruleQueries->replaceTimeVersion() !== $version
            || ($time instanceof FixedTimeDefinition && $time->sourceTimeVersion() !== $version)) {
            throw new OperationFailed(
                'time.data_upgrade_required',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $columns = $time->columns() + array_fill_keys(
            ['start_date', 'end_date', 'local_start', 'local_end', 'timezone', 'start_utc', 'end_utc'],
            null,
        );
        $columns = array_replace($columns, $this->absoluteColumns($rule, $time));
        if ($time instanceof RelativeTimeDefinition) {
            $this->requireRelativeParameters(isset($rule['parameters']) ? (string) $rule['parameters'] : null);
            $columns['parameters'] = $time->parameters();
        }
        if (isset($rule['temporal_digest'])
            && hash_equals(
                (string) $rule['temporal_digest'],
                $time->digest($version),
            )) {
            return;
        }
        $id = (string) $rule['id'];
        $queries = $this->ruleQueries;
        $queries->replaceAuthoredRule($columns, $time, $version, $id);
        $queries->advanceRule($id);
        $this->candidateChangeCapture->changed([(string) $rule['content_id']]);
        $queries->eraseCoverage($id);
        $queries->eraseOccurrences($id);
        // Replacement preserves the rule and override cardinalities. The generated eligibility
        // is the only classification input that can change with its new time definition.
        if ((int) $rule['read_supported'] !== $queries->readSupportedAfterWrite($id)) {
            $this->classificationMaintenance->invalidate([(string) $rule['content_id']]);
        }
        $this->collectionPeriods->changed([(string) $rule['content_id']]);
    }

    /** @param array<string,mixed> $rule
     * @return array<string,mixed>
     */
    private function absoluteColumns(array $rule, FixedTimeDefinition|RelativeTimeDefinition $time): array
    {
        if (!$time instanceof FixedTimeDefinition) {
            return [];
        }
        $columns = [];
        if (null !== $time->recurrence || RecurrenceRuleProvider::KEY === ($rule['provider_key'] ?? null)) {
            $this->requireAbsoluteParameters($rule);
            $columns['provider_key'] = $time->provider();
            $columns['parameters'] = $time->parameters();
            $columns['rrule'] = $time->columns()['rrule'] ?? null;
        }

        return $columns;
    }

    /** Converting or replacing supported absolute rules must never discard unknown parameter bytes.
     * @param array<string,mixed> $rule
     */
    private function requireAbsoluteParameters(array $rule): void
    {
        if (FixedRuleProvider::KEY === ($rule['provider_key'] ?? null) && null !== ($rule['rrule'] ?? null)) {
            throw new OperationFailed('time.absolute_source_unsupported');
        }
        $provider = match ($rule['provider_key'] ?? null) {
            FixedRuleProvider::KEY => new FixedRuleProvider(),
            RecurrenceRuleProvider::KEY => new RecurrenceRuleProvider(),
            default => throw new OperationFailed('time.absolute_source_unsupported'),
        };
        try {
            (new PayloadValidator($provider->schemas()))->validate(
                (string) ($rule['parameters'] ?? ''),
                $provider->describe()->payloadSchema,
            );
        } catch (InvalidArgumentException|DomainException) {
            throw new OperationFailed('time.absolute_source_unsupported');
        }
    }

    private function requireRelativeParameters(#[SensitiveParameter] ?string $parameters): void
    {
        if (null === $parameters) {
            throw new OperationFailed('time.relative_source_unsupported');
        }
        try {
            (new PayloadValidator((new RelativeRuleProvider())->schemas()))
                ->validate($parameters, 'urn:calendify:payload:time-relative:1');
        } catch (InvalidArgumentException|DomainException) {
            throw new OperationFailed('time.relative_source_unsupported');
        }
    }
}
