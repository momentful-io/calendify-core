<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Extension\Contract\Type\PublicationTypeProvider;

/** Validated deployment policy. Role UUIDs and scoped assignments remain persistent domain state. */
class RoleRules
{
    /** @var array<string,list<string>> */
    protected array $roles;
    /** @var list<string> */
    protected array $defaults;

    /** @param array<array-key,mixed>|null $roles
     * @param array<array-key,mixed> $defaultRoles
     * @param list<string> $extensionActions Installed type descriptor action names
     */
    public function __construct(?array $roles = null, array $defaultRoles = [], array $extensionActions = [])
    {
        $known = array_unique([...array_merge(...array_values(self::builtins())), ...$extensionActions]);
        $this->roles = self::validateRoles($roles ?? self::builtins(), $known);
        if (!in_array(CoreAction::RolesManage->value, $this->roles['calendify.administrator'] ?? [], true)) {
            throw new InvalidInput('roles.administrator_required');
        }
        if (!array_is_list($defaultRoles)) {
            throw new InvalidInput('registration.invalid_default_roles');
        }
        foreach ($defaultRoles as $key) {
            if (!is_string($key) || !array_key_exists($key, $this->roles)) {
                throw new InvalidInput('registration.unknown_default_role');
            }
        }
        $this->defaults = array_values(array_unique($defaultRoles));
    }

    /** @return array<string,list<string>> */
    public static function builtins(): array
    {
        return [
            'calendify.administrator' => [
                CoreAction::RolesManage->value,
                CoreAction::ModerationHold->value,
                CoreAction::ModerationRelease->value,
                CoreAction::ModerationStatus->value,
                CoreAction::CategoryManage->value,
            ],
            'calendify.provider' => [CoreAction::PublisherCreate->value],
            'calendify.publisher_owner' => [
                CoreAction::PublisherManage->value,
                CoreAction::PublisherReadPrivate->value,
                CoreAction::PublicationReadPrivate->value,
                'event.create',
                'event.manage',
                'event.publish',
                'event.link.edit',
                'event.location.edit',
                'event.people.edit',
                CoreAction::LocationManage->value,
                CoreAction::LocationUse->value,
                CoreAction::PersonManage->value,
                CoreAction::PersonUse->value,
                CoreAction::CategoryManage->value,
                CoreAction::CategoryUse->value,
                'event.categories.edit',
                'calendar.categories.edit',
                'collection.create',
                'calendar.manage',
                'collection.publish',
                CoreAction::PublicationDelete->value,
                CoreAction::PublicationStatus->value,
                CoreAction::ContentImportFile->value,
                CoreAction::MediaManage->value,
                CoreAction::MediaUse->value,
                'schedule.create_for_event',
                'schedule.manage',
                'schedule.categories.edit',
                'session.create_in_schedule',
                'session.manage',
                'session.publish',
                'session.link.edit',
                'session.location.edit',
                'session.people.edit',
                'session.categories.edit',
                'programme.create',
                'programme.manage',
                'programme.categories.edit',
                'entry.create',
                'entry.manage',
                'entry.publish',
                'entry.link.edit',
                'entry.location.edit',
                'entry.people.edit',
                'entry.categories.edit',
            ],
            'calendify.moderator_inspector' => [CoreAction::ModerationInspect->value],
        ];
    }

    /** Validate and normalize each configured role's closed action list.
     * @param array<array-key,mixed> $validated
     * @param array<int,string> $known
     *
     * @return array<string,list<string>>
     */
    private static function validateRoles(array $validated, array $known): array
    {
        foreach ($validated as $key => &$permissions) {
            if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $key)
                || !is_array($permissions)
                || !array_is_list($permissions)) {
                throw new InvalidInput('roles.invalid_configuration');
            }
            foreach ($permissions as $permission) {
                if (!is_string($permission) || !in_array($permission, $known, true)) {
                    throw new InvalidInput('roles.unknown_permission');
                }
            }
            $permissions = array_values(array_unique($permissions));
            sort($permissions, SORT_STRING);
        }
        unset($permissions);

        return $validated;
    }

    /** @param array<array-key,mixed>|null $roles
     * @param array<array-key,mixed> $defaultRoles
     * @param iterable<PublicationTypeProvider> $providers
     */
    public static function forTypes(?array $roles, array $defaultRoles, iterable $providers): self
    {
        $actions = [];
        foreach ($providers as $provider) {
            $type = $provider->describe();
            foreach (
                [
                    'createAction',
                    'manageAction',
                    'publishAction',
                    'linkAction',
                    'locationAction',
                    'personAction',
                    'categoryAction',
                    'roomAction',
                ] as $property
            ) {
                if (null !== $type->{$property}) {
                    $actions[] = $type->{$property};
                }
            }
        }

        return new self($roles, $defaultRoles, $actions);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->roles);
    }

    /** @return list<string> */
    public function defaultRoles(): array
    {
        return $this->defaults;
    }

    /** @return list<string> */
    public function permissions(string $key): array
    {
        return $this->roles[$key] ?? [];
    }

    /** @return list<string> */
    public function granting(string $action): array
    {
        return array_keys(
            array_filter($this->roles, static fn(array $permissions): bool => in_array($action, $permissions, true)),
        );
    }

    /** Decimal, opaque consent revision; changing configured actions invalidates stale offers/grants. */
    public function version(string $key): string
    {
        if (!array_key_exists($key, $this->roles)) {
            throw new OperationFailed('roles.not_configured');
        }

        return (string) (1 + hexdec(substr(hash('sha256', $key . '\0' . implode('\0', $this->roles[$key])), 0, 15)));
    }
}
