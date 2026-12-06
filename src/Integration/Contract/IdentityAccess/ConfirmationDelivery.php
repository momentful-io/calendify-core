<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\ConfirmationMessage;
use SensitiveParameter;

/** A synchronous mail/sink boundary invoked once after the database commits. */
interface ConfirmationDelivery
{
    public function send(#[SensitiveParameter] ConfirmationMessage $message): void;
}
