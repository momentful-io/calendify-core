<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RelativeUnitReadProvider;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;
use Calendify\Core\Extension\Contract\Time\TimeRuleProvider;
use Calendify\Core\Shared\Json\PayloadValidator;
use SensitiveParameter;

/** Built-ins and independently installed providers share one provisional contract.
 * @internal
 */
final readonly class RuleRegistry
{
    /** Stable persisted identities of the supplied providers, independent of their PHP class names. */
    public const string FIXED_PREPARATION_IDENTITY = 'calendify.builtin.fixed';
    public const string RELATIVE_PREPARATION_IDENTITY = 'calendify.builtin.relative';
    public const string RECURRENCE_PREPARATION_IDENTITY = 'calendify.builtin.recurrence';

    /** @var array<string, TimeRuleProvider> */
    private array $providers;
    /** @var array<string, RuleProviderDefinition> */
    private array $definitions;
    private PayloadValidator $payloads;

    /** @param iterable<TimeRuleProvider> $providers */
    public function __construct(iterable $providers)
    {
        $installed = [];
        $definitions = [];
        $schemas = [];
        foreach ($providers as $provider) {
            $definition = $provider->describe();
            if (isset($installed[$definition->key])) {
                throw new OperationFailed('time.duplicate_provider');
            }
            $installed[$definition->key] = $provider;
            $definitions[$definition->key] = $definition;
            foreach ($provider->schemas() as $schema) {
                $schemas[] = $schema;
            }
        }
        $this->providers = $installed;
        $this->definitions = $definitions;
        $this->payloads = new PayloadValidator($schemas);
        foreach ($definitions as $definition) {
            if (!$this->payloads->supports($definition->payloadSchema)) {
                throw new OperationFailed(
                    'time.provider_schema_missing',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
        }
    }

    /** Common native default; explicit host registries can still omit/replace capabilities. */
    public static function builtins(): self
    {
        return new self([new FixedRuleProvider(), new RelativeRuleProvider(), new RecurrenceRuleProvider()]);
    }

    /** @return array<string,true> Closed shared relative-unit layout, never extension-supplied SQL. */
    public function relativeUnitReaders(): array
    {
        $readers = [];
        foreach ($this->providers as $key => $provider) {
            if ($provider instanceof RelativeUnitReadProvider && $provider->supportsRelativeUnitReading()) {
                $readers[$key] = true;
            }
        }

        return $readers;
    }

    /** Current producer/provider/time identity for controlled-write unit admission.
     * This is not authorization or a substitute for a canonical source fingerprint.
     */
    public function preparationIdentity(string $timeVersion): string
    {
        return hash(
            'sha256',
            json_encode(['evaluation-generation/1', $timeVersion, $this->preparationVersions()], \JSON_THROW_ON_ERROR),
            true,
        );
    }

    /** @return array<string, array{string, string, string, string}> Explicit installed contracts, never reflection. */
    public function preparationVersions(): array
    {
        $versions = [];
        foreach ($this->definitions as $key => $definition) {
            // Supplied providers keep a stable identity when their classes move; other providers use their class.
            $implementation = $this->providers[$key]::class;
            $identity = match ($implementation) {
                FixedRuleProvider::class => self::FIXED_PREPARATION_IDENTITY,
                RelativeRuleProvider::class => self::RELATIVE_PREPARATION_IDENTITY,
                RecurrenceRuleProvider::class => self::RECURRENCE_PREPARATION_IDENTITY,
                default => $implementation,
            };
            $versions[$key] = [
                $identity,
                $definition->version,
                $definition->contractVersion,
                $definition->payloadSchema,
            ];
        }
        ksort($versions, \SORT_STRING);

        return $versions;
    }

    /** @return list<mixed> Ordered semantic inputs, never database-formatted JSON text */
    public function inputs(RuleInput $rule): array
    {
        $inputs = $this->validatedInputs($rule);
        $definition = $this->definitions[$rule->provider];

        $normalized = [
            (string) $rule->content,
            (string) $rule->series,
            $definition->key,
            $definition->version,
            $definition->contractVersion,
            $definition->payloadSchema,
            $rule->fields,
            $inputs,
        ];
        if (null !== $rule->anchor) {
            $normalized[] = $rule->anchor->temporalInputs();
        }

        return $normalized;
    }

    /** @return list<mixed> */
    private function validatedInputs(RuleInput $rule): array
    {
        $provider = $this->require($rule->provider);
        $this->validateParameters($rule->provider, $rule->parameters);
        $inputs = $provider->temporalInputs($rule);
        if (!array_is_list($inputs)) {
            throw new OperationFailed('time.invalid_provider_inputs');
        }

        return $inputs;
    }

    public function require(string $key): TimeRuleProvider
    {
        return $this->providers[$key] ?? throw new OperationFailed(
            'time.provider_unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        );
    }

    public function validateParameters(string $provider, #[SensitiveParameter] string $parameters): void
    {
        $definition = $this->definitions[$provider] ?? throw new OperationFailed(
            'time.provider_unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        );
        if (\strlen($parameters) > 65536) {
            throw new InvalidInput('time.parameters_too_large');
        }
        $this->payloads->validate($parameters, $definition->payloadSchema);
    }

    /** Required provider/schema validation without building a discarded strict semantic vector. */
    public function validate(RuleInput $rule): void
    {
        $this->validatedInputs($rule);
    }

    /** The indexed reader is valid only for the exact built-in fixed semantics. */
    public function requireFixedReader(): void
    {
        $provider = $this->require(FixedRuleProvider::KEY);
        $definition = $provider->describe();
        if (!$provider instanceof FixedRuleProvider || '1' !== $definition->version
            || '0.1' !== $definition->contractVersion
            || 'urn:calendify:payload:time-fixed:1' !== $definition->payloadSchema) {
            throw new OperationFailed(
                'time.fixed_reader_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }
}
