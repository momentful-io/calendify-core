<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Authority;

use Calendify\Core\Api\Value\Identity;

/** Current locked authority, never a transport DTO or an implicitly stringifiable SQL key. */
final readonly class AccountAuthority
{
    public function __construct(public string $id, public ?ClientGrant $client = null, public ?Identity $uuid = null) {}

    public function readsPublication(string $publisher, string $publication): bool
    {
        return $this->permits('publication.read', $publisher, $publication)
            || $this->permits(CoreAction::PublicationReadPrivate->value, $publisher, $publication);
    }

    public function permits(string $action, ?string $publisher = null, ?string $publication = null): bool
    {
        return null === $this->client || $this->client->permits($action, $publisher, $publication);
    }
}
