<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Persistence\Connection\CompactReadRow;
use DomainException;
use InvalidArgumentException;
use LogicException;

/** Current authoritative rule/exception capture with size admission before full payload reads.
 * Concrete provider, identity and source DTOs belong to this bounded capture.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class AuthoredRuleDefinitions
{
    private CompactReadRow $guards;

    public function __construct(
        private SeriesDefinitions $seriesDefinitions,
        private SeriesEvaluator $evaluator,
        private RuleQueries $ruleQueries,
        private bool $temporalOnly = false,
    ) {
        $this->guards = new CompactReadRow();
    }

    /**
     * @param list<array<string, mixed>> $owners Already authorized/locked, distinct content owners
     * @param (callable(string,string,string):bool)|null $required Current content/rule/shape facts only
     * @param (callable(RuleInput,list<OccurrenceException>):void)|null $unavailable Display-only fallback for unavailable providers/formats; errors still fail temporal reads
     *
     * @return array<string, list<PreparedRuleDefinition>> Internal content key -> prepared definitions
     */
    public function capture(
        array $owners,
        string $timeVersion,
        ?callable $required = null,
        bool $semanticContext = true,
        ?StreamProfile $profile = null,
        ?RelativeRuleWindow $relative = null,
        ?callable $unavailable = null,
    ): array {
        if (\count($owners) > 500) {
            throw new LogicException('reader.invalid_authored_scope');
        }
        $metadata = [];
        foreach ($owners as $owner) {
            $metadata['p' . $owner['id']] = $owner;
        }
        if ([] === $metadata) {
            return [];
        }
        $normalizer = $this->seriesDefinitions;
        $captured = [];
        $after = null;
        do {
            [$rows, $after, $count] = $this->batch(array_column($owners, 'id'), $after, $required, $profile, $relative);
            $overrides = [] === $rows
                ? []
                : (new RuleOverrides(
                    ruleQueries: $this->ruleQueries,
                    temporalOnly: $this->temporalOnly,
                ))->load($rows);
            foreach ($rows as $row) {
                $owner = $metadata['p' . $row['content_id']] ?? throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
                [$exceptions, $overrideGuard] = $normalizer->normalizeExceptions($overrides['r' . $row['id']] ?? []);
                $rule = $normalizer->ruleInput(
                    Identity::fromBytes((string) $owner['public_uuid']),
                    Identity::fromBytes((string) $row['public_uuid']),
                    $row,
                );
                $prepared = $this->prepare(
                    $rule,
                    $exceptions,
                    $row,
                    $overrideGuard,
                    $timeVersion,
                    $semanticContext,
                    $unavailable,
                );
                if (null !== $prepared) {
                    $captured['p' . $row['content_id']][] = $prepared;
                }
            }
        } while (500 === $count);

        return $captured;
    }

    /**
     * @param list<string> $contents
     * @param array{string,string}|null $after
     * @param (callable(string,string,string):bool)|null $required
     *
     * @return array{list<array<string, mixed>>, ?array{string,string}, int}
     */
    private function batch(
        array $contents,
        ?array $after,
        ?callable $required,
        ?StreamProfile $profile,
        ?RelativeRuleWindow $relative,
    ): array {
        $sizes = $this->ruleQueries->authoredBatchSizes($contents, $after, null !== $relative);
        $count = \count($sizes);
        $last = end($sizes);
        $next = false === $last ? null : [(string) $last['content_id'], (string) $last['id']];
        $wanted = $this->admitted($sizes, $required, $profile, $relative);
        if ([] === $wanted) {
            return [[], $next, $count];
        }
        $rows = $this->ruleQueries->authoredWantedRows($wanted);
        if (\count($rows) !== \count($wanted)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }

        return [$rows, $next, $count];
    }

    /**
     * @param list<array<string,mixed>> $sizes
     * @param (callable(string,string,string):bool)|null $required
     *
     * @return list<string>
     */
    private function admitted(
        array $sizes,
        ?callable $required,
        ?StreamProfile $profile,
        ?RelativeRuleWindow $relative,
    ): array {
        $wanted = [];
        foreach ($sizes as $size) {
            if (null !== $required
                && !$required(
                    (string) $size['content_id'],
                    (string) $size['id'],
                    (string) $size['shape'],
                )) {
                continue;
            }
            if (null !== $profile && !$profile->provider((string) $size['provider_key'])) {
                continue;
            }
            if ((int) $size['parameter_bytes'] > 65536) {
                throw new InvalidInput('time.parameters_too_large');
            }
            if (null !== $relative && !$relative->includes($size)) {
                continue;
            }
            $wanted[] = (string) $size['id'];
        }

        return $wanted;
    }

    /** @param list<OccurrenceException> $exceptions
     * @param array<string,mixed> $row
     * @param (callable(RuleInput,list<OccurrenceException>):void)|null $unavailable
     */
    private function prepare(
        RuleInput $rule,
        array $exceptions,
        array $row,
        string $overrideGuard,
        string $timeVersion,
        bool $semanticContext,
        ?callable $unavailable,
    ): ?PreparedRuleDefinition {
        try {
            $guard = $fingerprint = '';
            if ($semanticContext) {
                $guard = $this->guards->hash($row, [$overrideGuard, $timeVersion]);
                $fingerprint = $this->evaluator->fingerprint($rule, $exceptions, $timeVersion);
            } else {
                $this->evaluator->validate($rule);
            }

            return new PreparedRuleDefinition(
                $rule, $exceptions, $fingerprint, $guard, $this->evaluator->prepare($rule),
            );
        } catch (InvalidArgumentException|DomainException $failure) {
            if (null === $unavailable
                || ($failure instanceof DomainException
                    && !\in_array(
                        $failure->getMessage(),
                        ['time.provider_unavailable', 'payload.unsupported'],
                        true,
                    ))) {
                throw $failure;
            }
            $unavailable($rule, $exceptions);

            return null;
        }
    }
}
