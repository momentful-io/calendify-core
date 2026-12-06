<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\AccountSettings;
use Calendify\Core\Api\Media\Dto\AvatarState;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** One account aggregate revision; Core checks current authority and the locked version. */
final readonly class AccountSettingsPreconditions
{
    public function __construct(private ApiContext $context) {}

    /** Parse the client's aggregate revision without reading settings or linked publishers. */
    public function versionFor(Identity $id): string
    {
        $request = $this->context->request();
        if ([] !== $request->query->all() || $request->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }

        return EntityTags::expectedVersion($request->headers->get('If-Match'), 'account', $id);
    }

    public function expose(AccountSettings|AvatarState $settings): void
    {
        $request = $this->context->request();
        $request->attributes->set('_calendify_write_etag', $this->tag($settings));
        $request->attributes->set('_calendify_resource', (string) $settings->id);
    }

    public function tag(AccountSettings|AvatarState $state): string
    {
        return EntityTags::aggregateTag('account', $state->id, $state->version);
    }
}
