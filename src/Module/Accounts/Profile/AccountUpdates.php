<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Profile;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\AccountRevision;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Payload\AccountPayloads;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** One sparse update for human and managed profiles; private preferences stay with their human owner.
 * The authority, patch, persistence and acknowledgement types share this single write boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class AccountUpdates
{
    public function __construct(
        private AccountStore $accountStore,
        private ActionAccess $actionAccess,
        private PublisherAccess $publisherAccess,
    ) {}

    /** Apply selected fields after checking the current aggregate version and each private-field right. */
    public function patch(
        AccountAuthority $actor,
        Identity $id,
        string $expectedVersion,
        AccountPatch $patch,
    ): AccountRevision {
        $row = $this->target($actor, $id);
        if ($expectedVersion !== (string) $row['version']) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $values = $patch->values();
        if (array_key_exists('preferences', $values)) {
            $this->requirePreferences($actor, $id, $row);
        }
        $changes = $this->publicChanges($row, $values);
        $store = $this->accountStore;
        $preferences = $values['preferences'] ?? null;
        if (null !== $preferences) {
            $payloads = new AccountPayloads();
            $current = $payloads->preferences($payloads->data($store->preferences((string) $row['id']), 'preferences'));
            if ($current == $preferences) {
                $preferences = null;
            }
        }
        if ([] === $changes && null === $preferences) {
            return new AccountRevision($id, $expectedVersion);
        }
        $store->applyPatch((string) $row['id'], $changes, $preferences);

        return new AccountRevision($id, $store->version((string) $row['id']));
    }

    /** Lock the current target and check the actor's exact profile authority.
     * @return array<string,mixed>
     */
    public function target(AccountAuthority $actor, Identity $id): array
    {
        $row = ($this->accountStore)->updateTarget($id)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $this->requireWrite($actor, $id, $row);

        return $row;
    }

    /** Check profile write rights against current minimal metadata. A preflight reserves no write authority.
     * @param array<string,mixed> $row
     */
    public function requireWrite(AccountAuthority $actor, Identity $id, array $row): void
    {
        if ('active' !== $row['state'] || !in_array($row['kind'], ['user', 'managed'], true)) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        if ('user' === $row['kind']) {
            $this->requireHumanWrite($actor, $id, $row);

            return;
        }
        try {
            $this->actionAccess->require($actor, CoreAction::PublisherManage->value, (string) $row['id']);
        } catch (AuthorizationDenied $failure) {
            throw new AuthorizationDenied(
                $failure->actor,
                $failure->action,
                $id,
                $this->publisherAccess->readable($row + ['visibility' => $row['profile_visibility']], $actor)
                    ? 'access.denied' : 'resource.not_found',
            );
        }
    }

    /** @param array<string,mixed> $row Current human profile metadata. */
    private function requireHumanWrite(AccountAuthority $actor, Identity $id, array $row): void
    {
        if ($actor->id === (string) $row['id'] && null === $actor->client) {
            return;
        }
        $readable = null !== $row['activated_at']
            && ('public' === $row['profile_visibility']
                || ('registered' === $row['profile_visibility'] && null === $actor->client));
        throw new AuthorizationDenied(
            $actor,
            'account.settings',
            $id,
            $readable ? 'access.denied' : 'resource.not_found',
        );
    }

    /** Admit private preferences only for the human owner without a client credential.
     * @param array<string,mixed> $row
     */
    private function requirePreferences(AccountAuthority $actor, Identity $id, array $row): void
    {
        if ($actor->id !== (string) $row['id'] || 'user' !== $row['kind'] || null !== $actor->client) {
            throw new AuthorizationDenied($actor, 'account.settings', $id);
        }
    }

    /** Normalize and validate the public field selection before comparing it with current state.
     * @param array<string,mixed> $row
     * @param array<string,mixed> $values
     *
     * @return array<string,mixed>
     */
    private function publicChanges(array $row, array $values): array
    {
        $before = [
            'displayName' => (string) $row['display_name'],
            'profileVisibility' => (string) $row['profile_visibility'],
            'biography' => (string) ($row['biography'] ?? ''),
            'website' => $row['website'],
            'publicSlug' => $row['public_slug'],
        ];
        $after = array_replace($before, array_diff_key($values, ['preferences' => true]));
        $after['biography'] ??= '';
        if ('' === $after['website']) {
            $after['website'] = null;
        }
        if (null !== $after['publicSlug']) {
            $after['publicSlug'] = ProfileAddresses::normalize($after['publicSlug']);
        }
        if (null !== $before['publicSlug'] && $before['publicSlug'] !== $after['publicSlug']) {
            throw new OperationFailed('profile.address_fixed', failureCode: 'profile.address_fixed');
        }
        $this->validate($after, 'managed' === $row['kind']);

        return array_filter(
            $after,
            static fn(mixed $value, string $key): bool => $value !== $before[$key],
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** Validate the coherent public profile before any field is written.
     * @param array<string,mixed> $values
     */
    public function validate(array $values, bool $requireName): void
    {
        $this->validateName($values['displayName'], $requireName);
        $this->validateBiography($values['biography']);
        $this->validateWebsite($values['website']);
        if (!in_array($values['profileVisibility'], ['private', 'registered', 'public'], true)) {
            throw new InvalidInput('account.invalid_settings');
        }
    }

    /** Check the display name while requiring a nonempty name for managed identities. */
    private function validateName(string $name, bool $requireName): void
    {
        if (!mb_check_encoding($name, 'UTF-8') || ($requireName && '' === trim($name))
            || mb_strlen($name, 'UTF-8') > 255
            || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new InvalidInput('account.invalid_settings');
        }
    }

    /** Check biography text while retaining its permitted line breaks. */
    private function validateBiography(string $biography): void
    {
        if (!mb_check_encoding($biography, 'UTF-8') || mb_strlen($biography, 'UTF-8') > 10000
            || preg_match(
                '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',
                $biography,
            )) {
            throw new InvalidInput('account.invalid_settings');
        }
    }

    /** Check that the optional website is a bounded HTTP address without credentials. */
    private function validateWebsite(?string $website): void
    {
        if (null !== $website
            && (strlen($website) > 2048 || false === filter_var($website, FILTER_VALIDATE_URL)
                || !in_array(parse_url($website, PHP_URL_SCHEME), ['https', 'http'], true)
                || null !== parse_url($website, PHP_URL_USER)
                || null !== parse_url($website, PHP_URL_PASS))) {
            throw new InvalidInput('account.invalid_settings');
        }
    }
}
