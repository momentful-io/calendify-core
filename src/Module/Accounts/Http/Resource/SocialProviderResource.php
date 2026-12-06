<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use SensitiveParameter;

/** Public provider metadata and browser-bound start proof; no provider app/account details. */
final readonly class SocialProviderResource
{
    public function __construct(
        public string $key,
        public string $type,
        #[SensitiveParameter] public string $start_token,
        public bool $signup_enabled = false,
        public string $signup_email_policy = 'defer',
        public bool $signup_captcha_required = false,
    ) {}
}
