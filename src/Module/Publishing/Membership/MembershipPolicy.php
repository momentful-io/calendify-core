<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\MemberValidationContext;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Module\Publishing\Persistence\MembershipQueries;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Closure;

/** Core owns capacity/authorization; the installed provider validates its supported semantics.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MembershipPolicy
{
    public function __construct(
        private TypeRegistry $types,
        private MembershipQueries $membershipQueries,
        private StorageKeys $storageKeys,
    ) {}

    /**
     * @param array<string, mixed> $parent
     * @param array<string, mixed> $child
     */
    public function validate(Identity $actor, MembershipDraft $draft, array $parent, array $child): void
    {
        if ('content' === $child['kind']
            && $this->types->definition((string) $child['type_key'])->contextType === $parent['type_key']
            && (string) $child['canonical_schedule_id'] !== (string) $parent['id']) {
            throw new OperationFailed('membership.canonical_context_mismatch');
        }
        $shapes = 'content' === $child['kind'] ? array_map(static fn(mixed $shape): string => (string) $shape,
            $this->membershipQueries->childTimeShapes($child)) : [];
        if ('content' === $child['kind']) {
            $rules = $this->membershipQueries->childRecurrenceRules($child);
            if (\count($rules) > 1000) {
                throw new OperationFailed('time.recurrence_context_limit');
            }
            foreach ($rules as $rule) {
                $this->types->requireRecurrence((string) $parent['type_key'], RecurrenceRule::fromString($rule));
            }
        }
        $publisher = $this->storageKeys->uuid(IdentityTable::Account, (string) $parent['publisher_id'])
            ?? throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $context = new MemberValidationContext(
            new ValidationContext($actor, $publisher),
            $this->types->definition((string) $child['type_key']),
            $shapes,
            $this->payload($parent),
            $this->payload($child),
        );
        $this->types->validateMember((string) $parent['type_key'], $draft, $context);
    }

    /** @param array<string, mixed> $row */
    private function payload(array $row): string
    {
        return $this->membershipQueries->childPayload($row);
    }

    /** @param array<string,mixed> $child */
    public function requireRecurrenceForContent(array $child, ?string $frequency): void
    {
        if (null !== $frequency && !\in_array($frequency, $this->recurrenceFrequencies($child), true)) {
            throw new OperationFailed('time.recurrence_not_supported');
        }
    }

    /** Shared direct-context authoring choices; no related title, identity or private payload leaves Core.
     * @param array<string,mixed> $child
     * @param Closure(array<string,mixed>):bool|null $readable advisory projection admission; writes validate every parent
     *
     * @return list<string>
     */
    public function recurrenceFrequencies(array $child, ?Closure $readable = null): array
    {
        $allowed = $this->types->recurrenceFrequencies((string) $child['type_key']);
        if ('content' !== $child['kind'] || [] === $allowed) {
            return $allowed;
        }
        $parentTypes = null === $readable ? $this->membershipQueries->recurrenceParentTypes((string) $child['id'])
            : $this->admittedParentTypes((string) $child['id'], $readable);
        if (null === $parentTypes) {
            return [];
        }
        foreach ($parentTypes as $parentType) {
            $allowed = array_values(array_intersect($allowed, $this->types->recurrenceFrequencies($parentType)));
        }

        return $allowed;
    }

    /** @param Closure(array<string,mixed>):bool $readable
     * @return list<string>|null null withholds a hint whose parent policy is not independently admitted
     */
    private function admittedParentTypes(string $child, Closure $readable): ?array
    {
        $types = [];
        foreach ($this->membershipQueries->recurrenceParents($child) as $parent) {
            if (!$readable($parent) || null === $this->types->find((string) $parent['type_key'])) {
                return null;
            }
            $types[] = (string) $parent['type_key'];
        }

        return $types;
    }

    /**
     * @param array<string, mixed> $parent
     * @param array<string, mixed> $child
     */
    public function capacity(array $parent, array $child, int $maxMembers): void
    {
        if (!$this->types->definition((string) $parent['type_key'])->allowsRepeatedChild
            && false !== $this->membershipQueries->existingChild($parent, $child)) {
            throw new OperationFailed('membership.duplicate_child');
        }
        if ((int) $this->membershipQueries->memberCount($parent) >= $maxMembers) {
            throw new OperationFailed('limits.members_exhausted');
        }
    }
}
