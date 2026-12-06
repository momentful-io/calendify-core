<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;

final readonly class CaptchaIssueInput
{
    public function __construct(public CaptchaPurpose $purpose, public string $locale = 'en') {}
}
