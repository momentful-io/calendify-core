<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

use SensitiveParameter;

/** Host-implemented presentation port for a challenge; no account authority is delegated to the presentation. */
interface CaptchaPresentation
{
    /** Render the six digits as an image; no answer in public metadata. */
    public function render(#[SensitiveParameter] string $digits, string $locale): Dto\CaptchaMedia;
}
