<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Extension;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\CollectionTypeProvider;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\EnumQueryAttribute;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\PublicationTypeProvider;
use Calendify\Core\Extension\Contract\Type\QueryableTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Shared\Json\PayloadValidator;
use SensitiveParameter;

/** Register and validate installed providers, typed drafts and temporal values.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class TypeRegistry
{
    /** @var array<string, PublicationTypeProvider> */
    private array $providers;
    /** @var array<string, TypeDefinition> */
    private array $definitions;
    /** @var array<string,array<string,EnumQueryAttribute>> */
    private array $queryAttributes;
    private PayloadValidator $payloads;

    /** @param iterable<PublicationTypeProvider> $providers
     * @param list<string> $recurrenceFrequencies
     * @param array<array-key,list<string>> $recurrenceByType
     */
    public function __construct(
        iterable $providers,
        private array $recurrenceFrequencies = RecurrenceRule::FREQUENCIES,
        private array $recurrenceByType = [],
        private bool $recurrenceAvailable = true,
    ) {
        self::validateRecurrenceConfiguration($this->recurrenceFrequencies, $this->recurrenceByType);
        $installed = [];
        $definitions = [];
        $schemas = [];
        foreach ($providers as $provider) {
            $definition = $provider->describe();
            $this->checkKind($provider, $definition);
            if (isset($installed[$definition->key])) {
                throw new OperationFailed('type.duplicate');
            }
            $installed[$definition->key] = $provider;
            $definitions[$definition->key] = $definition;
            foreach ($provider->schemas() as $schema) {
                $schemas[] = $schema;
            }
        }
        $this->providers = $installed;
        $this->definitions = $definitions;
        $this->queryAttributes = $this->declaredQueries($installed);
        foreach (array_keys($installed) as $key) {
            $this->checkDependencies($key, []);
            $context = $definitions[$key]->contextType;
            if (null !== $context && $definitions[$key]->kind === $this->definition($context)->kind) {
                throw new OperationFailed('type.invalid_context_kind');
            }
        }
        $this->payloads = new PayloadValidator($schemas);
        foreach ($definitions as $definition) {
            $this->requirePayloadSchema($definition);
        }
    }

    /** Pure existing policy validation, also used by secret-free operator inspection.
     * @param array<array-key,mixed> $frequencies
     * @param array<array-key,list<string>> $byType
     */
    public static function validateRecurrenceConfiguration(array $frequencies, array $byType): void
    {
        self::frequencyList($frequencies);
        foreach ($byType as $key => $frequencies) {
            if (!\is_string($key) || !preg_match('/\A[a-z][a-z0-9_-]*\.[a-z][a-z0-9_.-]{0,79}\z/', $key)) {
                throw new InvalidInput('time.invalid_recurrence_configuration');
            }
            self::frequencyList($frequencies);
        }
    }

    /** @param array<array-key,mixed> $frequencies */
    private static function frequencyList(array $frequencies): void
    {
        if (!array_is_list($frequencies)
            || !array_all(
                $frequencies,
                static fn(mixed $value): bool => \is_string($value)
                    && \in_array(
                        $value,
                        RecurrenceRule::FREQUENCIES,
                        true,
                    ),
            )
            || \count(array_unique($frequencies, \SORT_REGULAR)) !== \count($frequencies)) {
            throw new InvalidInput('time.invalid_recurrence_configuration');
        }
    }

    private function checkKind(PublicationTypeProvider $provider, TypeDefinition $definition): void
    {
        if ((PublicationKind::Entry === $definition->kind && !$provider instanceof ContentTypeProvider)
            || (PublicationKind::Collection === $definition->kind && !$provider instanceof CollectionTypeProvider)) {
            throw new OperationFailed('type.provider_kind_mismatch');
        }
    }

    /** @param array<string,PublicationTypeProvider> $providers
     * @return array<string,array<string,EnumQueryAttribute>>
     */
    private function declaredQueries(array $providers): array
    {
        $queries = [];
        foreach ($providers as $key => $provider) {
            if (!$provider instanceof QueryableTypeProvider) {
                continue;
            }
            $queries[$key] = [];
            foreach ($provider->queryAttributes() as $attribute) {
                if (!str_starts_with($attribute->key, $key . '.') || isset($queries[$key][$attribute->key])) {
                    throw new OperationFailed('type.invalid_query_attribute_owner');
                }
                $queries[$key][$attribute->key] = $attribute;
            }
            ksort($queries[$key], SORT_STRING);
        }

        return $queries;
    }

    /** @param non-empty-array<string,string> $requested
     * @return non-empty-array<string,EnumQueryAttribute>
     */
    public function queryAttributes(string $type, array $requested): array
    {
        $this->definition($type);
        $selected = [];
        foreach ($requested as $key => $value) {
            $attribute = $this->queryAttributes[$type][$key] ?? throw new OperationFailed(
                'type.query_capability_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
            if (!$attribute->accepts($value)) {
                throw new InvalidInput('catalogue.invalid_attribute_value');
            }
            $selected[$key] = $attribute;
        }

        return $selected;
    }

    public function definition(string $key): TypeDefinition
    {
        return $this->definitions[$key] ?? throw new OperationFailed(
            'type.unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        );
    }

    /** @param list<string> $path */
    private function checkDependencies(string $key, array $path): void
    {
        if (\in_array($key, $path, true)) {
            throw new OperationFailed('type.dependency_cycle');
        }
        $path[] = $key;
        $definition = $this->definition($key);
        $dependencies = null === $definition->contextType
            ? $definition->dependencies
            : [
                ...$definition->dependencies,
                $definition->contextType,
            ];
        foreach ($dependencies as $dependency) {
            $this->checkDependencies($dependency, $path);
        }
    }

    private function requirePayloadSchema(TypeDefinition $definition): void
    {
        if (!$this->payloads->supports($definition->payloadSchema)) {
            throw new OperationFailed('type.payload_schema_missing');
        }
    }

    /** @return list<TypeDefinition> Installed descriptors, shared by built-ins and extensions. */
    public function definitions(): array
    {
        return array_values($this->definitions);
    }

    public function supportsPayloadSchema(string $type, string $schema): bool
    {
        return ($this->definitions[$type]->payloadSchema ?? null) === $schema;
    }

    public function validateMember(string $parentType, MembershipDraft $draft, MemberValidationContext $context): void
    {
        $provider = $this->require($parentType);
        if (!$provider instanceof CollectionTypeProvider) {
            throw new OperationFailed('membership.not_collection');
        }
        $this->validatePayload($parentType, $context->parentPayload);
        $this->validatePayload($context->childType->key, $context->childPayload);
        if ([] !== $provider->validateMember($draft, $context)) {
            throw new OperationFailed('membership.type_invalid');
        }
    }

    public function require(string $key): PublicationTypeProvider
    {
        return $this->find($key) ?? throw new OperationFailed(
            'type.unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        );
    }

    public function find(string $key): ?PublicationTypeProvider
    {
        return $this->providers[$key] ?? null;
    }

    public function validatePayload(string $type, #[SensitiveParameter] string $raw): void
    {
        $this->payloads->validate($raw, $this->definition($type)->payloadSchema);
    }

    public function validate(PublicationDraft $draft, Identity $actor, bool $hasAuthoredTime = false): void
    {
        if ($draft->time instanceof FixedTimeDefinition && null !== $draft->time->recurrence) {
            $this->requireRecurrence($draft->type, $draft->time->recurrence);
        }
        if (PublicationKind::Collection === $this->definition($draft->type)->kind && null !== $draft->details) {
            throw new InvalidInput('publication.content_details_on_collection');
        }
        if ([] !== $this
                ->require($draft->type)->validate(
                    $draft,
                    new ValidationContext($actor, $draft->publisher, $hasAuthoredTime),
                )) {
            throw new InvalidInput('publication.type_invalid');
        }
    }

    public function requireRecurrence(string $type, RecurrenceRule $rule): void
    {
        if (!\in_array($rule->frequency, $this->recurrenceFrequencies($type), true)) {
            throw new OperationFailed('time.recurrence_not_supported');
        }
    }

    /** Current authoring choices only; configured restrictions never delete or reinterpret stored rules.
     * @return list<string>
     */
    public function recurrenceFrequencies(string $type): array
    {
        return !$this->recurrenceAvailable || !$this->definition($type)->supportsRecurrence
            ? []
            : array_values(
                array_intersect(
                    $this->recurrenceFrequencies,
                    $this->recurrenceByType[$type] ?? RecurrenceRule::FREQUENCIES,
                ),
            );
    }
}
