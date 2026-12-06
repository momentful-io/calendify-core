<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;

/**
 * @internal
 */
final readonly class CurrentAccount
{
    public function __construct(
        private ClientAuthorities $clientAuthorities,
        private Persistence\CurrentAccountQueries $accountQueries,
    ) {}

    /** @return array<string, mixed> Internal locked state, never a delivery DTO */
    public function lock(AuthenticatedAccount $actor): array
    {
        $account = $this->row($actor->id);
        $this->validate($account, $actor);
        $account['authority'] = $this->clientAuthorities->current($account, $actor);

        return $account;
    }

    /** @return array<string, mixed>|false */
    private function row(Identity $id, bool $write = true): array|false
    {
        return $this->accountQueries->currentByUuid($id, $write);
    }

    /**
     * @param array<string, mixed>|false $account
     *
     * @phpstan-assert array<string, mixed> $account
     */
    private function validate(array|false $account, AuthenticatedAccount $actor): void
    {
        if (false === $account || 'active' !== $account['state'] || null === $account['activated_at']
            || (string) $account['security_version'] !== $actor->securityVersion) {
            throw new AuthenticationDenied();
        }
    }

    /**
     * Nonlocking ordinary admission; an enclosing write retains shared authority locks.
     *
     * @return array<string, mixed> Internal current state, never a delivery DTO
     */
    public function read(AuthenticatedAccount $actor): array
    {
        $account = $this->row($actor->id, false);
        $this->validate($account, $actor);
        $account['authority'] = $this->clientAuthorities->current($account, $actor, false);

        return $account;
    }

    /** @return array{actor: array<string, mixed>, target: array<string, mixed>} */
    public function lockPair(AuthenticatedAccount $actor, Identity $target): array
    {
        $ids = [(string) $actor->id => $actor->id, (string) $target => $target];
        uasort($ids, static fn(Identity $first, Identity $second): int => strcmp($first->bytes(), $second->bytes()));
        $rows = [];
        foreach ($ids as $key => $id) {
            $rows[$key] = $this->row($id);
        }
        $current = $rows[(string) $actor->id];
        $this->validate($current, $actor);
        $current['authority'] = $this->clientAuthorities->current($current, $actor);
        $recipient = $rows[(string) $target];
        if (false === $recipient || 'active' !== $recipient['state'] || null === $recipient['activated_at']) {
            throw new OperationFailed('roles.active_target_required');
        }

        return ['actor' => $current, 'target' => $recipient];
    }

    /**
     * @param list<Identity> $recipients Grant recipients, never personal-mark owners
     *
     * @return array<string, array<string, mixed>> Current actor and surviving referenced accounts
     */
    public function lockMany(AuthenticatedAccount $actor, array $recipients): array
    {
        $ids = [(string) $actor->id => $actor->id];
        foreach ($recipients as $recipient) {
            $ids[(string) $recipient] = $recipient;
        }
        uasort($ids, static fn(Identity $left, Identity $right): int => strcmp($left->bytes(), $right->bytes()));
        $rows = [];
        foreach ($ids as $key => $id) {
            $row = $this->row($id);
            if (false !== $row) {
                $rows[$key] = $row;
            }
        }
        $this->validate($rows[(string) $actor->id] ?? false, $actor);
        $rows[(string) $actor->id]['authority'] = $this->clientAuthorities->current($rows[(string) $actor->id], $actor);

        return $rows;
    }
}
