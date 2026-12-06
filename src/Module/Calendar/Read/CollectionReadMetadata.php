<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Calendar\Persistence\ClassificationQueries;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Operation\OperationScope;
use DomainException;
use JsonException;

/**
 * Actor-independent source classification, maintained by supported writes.
 * The revision is a publication fence, never an authorization or semantic cursor revision.
 * Missing metadata uses authoritative discovery; no ordering rows need reconstruction.
 *
 * Classification and candidate readiness share transaction, policy and persistence contracts.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CollectionReadMetadata
{
    public function __construct(
        private OperationScope $operationScope,
        private ClassificationCacheMode $classificationMode,
        private ClassificationQueries $classificationQueries,
        private CandidateOrderQueries $candidateOrderQueries,
        private ReadFreshness $readFreshness,
    ) {}

    /**
     * @return array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}|null
     *
     * @phpstan-impure
     */
    public function load(string $root, ?ReadFreshnessState $verify = null, bool $current = false): ?array
    {
        if (ClassificationCacheMode::Disabled === $this->mode()) {
            return null;
        }
        $row = $this->classificationQueries->classification($root, $current);
        if (false === $row) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        if (null === $row['metadata'] || (string) $row['source_revision'] !== (string) $row['read_revision']) {
            return null;
        }

        if (null !== $verify
            && (!\is_string($row['seal'])
                || !hash_equals(
                    $row['seal'],
                    $verify->seal(
                        $this->header($root, (string) $row['source_revision'], $verify),
                        (string) $row['metadata'],
                    ),
                ))) {
            return null;
        }
        try {
            return $this->decode((string) $row['metadata']);
        } catch (JsonException|DomainException) {
            return null;
        }
    }

    /** Resolve the trusted cache lifecycle without reading SQL or accepting request input. */
    public function mode(): ClassificationCacheMode
    {
        return $this->classificationMode;
    }

    private function header(string $root, string $revision, ReadFreshnessState $state): string
    {
        return "collection-classification/1\0" . $state->epoch . "\0" . $root . "\0" . $revision . "\0";
    }

    /** @return array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}} */
    private function decode(string $encoded): array
    {
        $value = json_decode($encoded, true, 8, \JSON_THROW_ON_ERROR);
        if (!\is_array($value)
            || !isset($value['ids'], $value['guards'], $value['direct'], $value['fixed'], $value['rules'])
            || !\is_array($value['ids'])
            || !array_is_list($value['ids'])
            || \count($value['ids']) > 501
            || !\is_bool($value['direct'])
            || !\is_bool($value['fixed'])
            || !\is_bool($value['rules'])) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $this->validateIds($value['ids']);
        $this->validateGuards($value['ids'], $value['guards']);

        return [
            'ids' => $value['ids'],
            'guards' => $value['guards'],
            'direct' => $value['direct'],
            'fixed' => $value['fixed'],
            'rules' => $value['rules'],
        ] + $this->planning($value);
    }

    /** @param list<mixed> $ids
     * @phpstan-assert list<string> $ids
     */
    private function validateIds(array $ids): void
    {
        foreach ($ids as $id) {
            if (!\is_string($id) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $id)) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
        }
    }

    /** @param list<string> $ids
     * @phpstan-assert array<string,string> $guards
     */
    private function validateGuards(array $ids, mixed $guards): void
    {
        if (!\is_array($guards) || \count($guards) !== \count($ids)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        foreach ($ids as $id) {
            $guard = $guards['p' . $id] ?? null;
            if (!\is_string($guard) || !preg_match('/\A[0-9a-f]{64}\z/', $guard)) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
        }
    }

    /** @param array<mixed> $value
     * @return array{workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}
     */
    private function planning(array $value): array
    {
        $output = [];
        if (array_key_exists('workRows', $value)) {
            if (!\is_int($value['workRows']) || $value['workRows'] < 0) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            $output['workRows'] = $value['workRows'];
        }
        if (array_key_exists('temporalBounds', $value)) {
            $output['temporalBounds'] = $this->decodeTemporalBounds($value['temporalBounds']);
        }

        return $output;
    }

    /** @return array{native:bool,relative:bool,other:bool,recurrenceDays:?int} */
    private function decodeTemporalBounds(mixed $bounds): array
    {
        if (!\is_array($bounds) || !\is_bool($bounds['native'] ?? null) || !\is_bool($bounds['relative'] ?? null)
            || !\is_bool($bounds['other'] ?? null)
            || !array_key_exists('recurrenceDays', $bounds)
            || !$this->validDuration($bounds['recurrenceDays'])) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }

        return [
            'native' => $bounds['native'],
            'relative' => $bounds['relative'],
            'other' => $bounds['other'],
            'recurrenceDays' => $bounds['recurrenceDays'],
        ];
    }

    /** @phpstan-assert-if-true int|null $days */
    private function validDuration(mixed $days): bool
    {
        return null === $days || (\is_int($days) && $days >= 0);
    }

    /** Authoritative classification at this operation's MVCC point; publish only against its current revision.
     * @param array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}} $metadata
     *
     * @return array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}
     */
    public function publish(string $root, array $metadata, ReadFreshnessState $state): array
    {
        $revision = $this->classificationQueries->sourceRevision($root);
        if (false === $revision) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $current = $this->classificationQueries->lockSourceRevision($root);
        if ((string) $current !== (string) $revision) {
            return $metadata;
        }
        $classification = $metadata;
        // Classification and finite ordering have separate lifecycles. A classifier
        // refresh must neither erase a current candidate nor promote an invalid one.
        $row = $this->candidateOrderQueries->metadata([$root], current: true)[0] ?? null;
        try {
            $stored = null === $row || null === $row['metadata']
                ? []
                : json_decode(
                    (string) $row['metadata'],
                    true,
                    16,
                    \JSON_THROW_ON_ERROR,
                );
        } catch (JsonException) {
            $stored = [];
        }
        if (null !== $row && \is_array($stored['candidate'] ?? null)) {
            $candidate = $stored['candidate'];
            $coverage = new CandidateCoverage(
                providers: RuleRegistry::builtins(),
                operationScope: $this->operationScope,
                classificationMode: $this->classificationMode,
                readFreshness: $this->readFreshness,
                candidateOrderQueries: $this->candidateOrderQueries,
            );
            if (null === $coverage->retained($row)) {
                $candidate['ready'] = false;
                $candidate['reason'] ??= 'source_or_environment_changed';
            }
            $metadata['candidate'] = $candidate;
        }
        $encoded = json_encode($metadata, \JSON_THROW_ON_ERROR);
        $seal = $state->seal($this->header($root, (string) $revision, $state), $encoded);
        $this->classificationQueries->publishClassification($encoded, $seal, $root, $revision);

        return $classification;
    }

    /** Add independent candidate readiness without certifying an old policy classification.
     * @param array<string,mixed> $candidate
     * @param array<string,mixed>|null $document stable classification fields captured before readiness invalidation
     */
    public function publishCandidate(
        string $root,
        array $candidate,
        ReadFreshnessState $state,
        ?array $document = null,
    ): void {
        $queries = $this->classificationQueries;
        // Capture may have waited behind another source writer after this transaction's
        // snapshot began. Publish against the locked current revision, not that snapshot.
        $row = $queries->classification($root, current: true);
        if (false === $row) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        $metadata = $document ?? (null === $row['metadata']
            ? []
            : json_decode(
                (string) $row['metadata'],
                true,
                16,
                \JSON_THROW_ON_ERROR,
            ));
        $metadata['candidate'] = $candidate + ['revision' => (string) $row['read_revision']];
        $encoded = json_encode($metadata, \JSON_THROW_ON_ERROR);
        $revision = null === $row['source_revision'] ? '0' : (string) $row['source_revision'];
        $seal = $state->seal($this->header($root, $revision, $state), $encoded);
        $queries->publishCandidate($root, $encoded, $seal);
    }
}
