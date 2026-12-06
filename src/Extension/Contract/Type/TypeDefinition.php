<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;

/** Immutable type-plugin descriptor and supported domain capabilities; its version participates in semantic identity. */
final readonly class TypeDefinition
{
    /** @var list<string> */
    public array $personRoles;

    /** @param list<string> $dependencies
     * @param array<array-key,mixed> $personRoles runtime admission to the declared role list
     */
    public function __construct(
        public string $key,
        public PublicationKind $kind,
        public string $payloadSchema,
        public string $createAction,
        public string $manageAction,
        public string $publishAction,
        public bool $allowsRepeatedChild = false,
        public array $dependencies = [],
        public string $contractVersion = '0.1',
        public bool $personallyStartable = false,
        public ?string $linkAction = null,
        public ?string $locationAction = null,
        public ?string $personAction = null,
        array $personRoles = [],
        public ?string $categoryAction = null,
        public ?string $contextType = null,
        public ?string $roomAction = null,
        public bool $resolveRelativeFromContext = false,
        public bool $derivePeriodFromMembers = false,
        public bool $supportsRecurrence = false,
    ) {
        foreach (
            array_filter(
                [
                    $key,
                    $createAction,
                    $manageAction,
                    $publishAction,
                    $linkAction,
                    $locationAction,
                    $personAction,
                    $categoryAction,
                    $contextType,
                    $roomAction,
                ],
                static fn(?string $value): bool => null !== $value,
            ) as $identifier
        ) {
            if (!preg_match('/\A[a-z][a-z0-9_-]*\.[a-z][a-z0-9_.-]{0,79}\z/', $identifier)
                || \strlen($identifier) > 96) {
                throw new InvalidInput('type.invalid_descriptor');
            }
        }
        if (!str_starts_with($payloadSchema, 'urn:') || '0.1' !== $contractVersion) {
            throw new OperationFailed('type.incompatible_descriptor');
        }
        $this->collectionCapabilities();
        $this->personRoles = $this->peopleCapability($personRoles);
    }

    private function collectionCapabilities(): void
    {
        if ($this->personallyStartable && PublicationKind::Collection !== $this->kind) {
            throw new OperationFailed('type.invalid_start_capability');
        }
        $this->timeCapabilities();
        if (null !== $this->roomAction && PublicationKind::Collection !== $this->kind) {
            throw new OperationFailed('type.invalid_room_capability');
        }
    }

    private function timeCapabilities(): void
    {
        if (($this->resolveRelativeFromContext || $this->derivePeriodFromMembers) && PublicationKind::Collection !== $this->kind) {
            throw new OperationFailed('type.invalid_collection_time_capability');
        }
        if ($this->resolveRelativeFromContext && null === $this->contextType) {
            throw new OperationFailed('type.time_context_required');
        }
    }

    /** @param array<array-key,mixed> $roles
     * @return list<string>
     */
    private function peopleCapability(array $roles): array
    {
        if (!array_is_list($roles)
            || (null === $this->personAction) !== ([] === $roles)
            || (null !== $this->personAction && PublicationKind::Entry !== $this->kind)) {
            throw new OperationFailed('type.invalid_people_capability');
        }
        $seen = [];
        $validated = [];
        foreach ($roles as $role) {
            if (!\is_string($role) || !preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $role) || isset($seen[$role])) {
                throw new OperationFailed('type.invalid_people_capability');
            }
            $seen[$role] = true;
            $validated[] = $role;
        }

        return $validated;
    }

    public function labelKey(): string
    {
        return 'type.' . $this->key . '.label';
    }

    /** Required canonical context, or optional initial membership of independent programme content. */
    public function acceptsCreationContext(?self $parent): bool
    {
        if (null !== $this->contextType) {
            return $parent?->key === $this->contextType;
        }

        return null === $parent || (PublicationKind::Entry === $this->kind && PublicationKind::Collection === $parent->kind);
    }
}
