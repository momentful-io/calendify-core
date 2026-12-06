<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Calendify\Core\Api\IdentityAccess\Dto\AccountRevision;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;

/** Expose the committed aggregate revision; Core owns locked authorization and CAS. */
final readonly class WriteState
{
    public function __construct(private ApiContext $context) {}

    public function expose(PublicationRevision|AccountRevision $state): void
    {
        $request = $this->context->request();
        $request->attributes->set('_calendify_write_etag', EntityTags::tag($state));
        $request->attributes->set('_calendify_resource', (string) $state->id);
    }
}
