<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use LogicException;

/** One operation's admitted item-local private-read facts; no ancestor authorization cache.
 * @internal
 */
final class PublicationReadScope
{
    /** @var array<string, true> */
    private array $privateGrants = [];

    public function __construct(private readonly ?AccountAuthority $account, private readonly RoleGrants $roleGrants)
    {
        if (null !== $account) {
            $this->privateGrants = $this->roleGrants->scopes($account->id, CoreAction::PublicationReadPrivate->value);
        }
    }

    /** @return list<string> Current per-publication exceptions to otherwise equivalent private-read policy */
    public function publicationExceptions(): array
    {
        $ids = [];
        foreach (array_keys($this->privateGrants) as $key) {
            if (str_starts_with($key, 'publication:')) {
                $ids[] = substr($key, 12);
            }
        }
        if (null !== $this->account?->client?->publication) {
            $ids[] = $this->account->client->publication;
        }

        return array_values(array_unique($ids));
    }

    /**
     * A group representative's exact grant cannot authorize its siblings.
     * Exact targets are independently admitted by the caller.
     */
    public function withoutDirectGrant(string $publication): self
    {
        $copy = clone $this;
        unset($copy->privateGrants['publication:' . $publication]);

        return $copy;
    }

    /** @param array<string, mixed> $row Already readable through this prepared scope */
    public function recordContext(array $row, CalendarReadContext $context, bool $displayPublisher = false): void
    {
        $context->publication($row, $displayPublisher);
    }

    /** @param array<string, mixed> $row */
    public function allowsPrivate(AccountAuthority $account, array $row): bool
    {
        $this->requireAccount($account);

        return $account->permits(CoreAction::PublicationReadPrivate->value, (string) $row['publisher_id'], (string) $row['id'])
            && (isset($this->privateGrants['global'])
                || isset(
                    $this->privateGrants['publisher:' . $row['publisher_id']],
                )
                || isset($this->privateGrants['publication:' . $row['id']]));
    }

    public function requireAccount(?AccountAuthority $account): void
    {
        if ($this->account !== $account) {
            throw new LogicException('reader.scope_account_mismatch');
        }
    }
}
