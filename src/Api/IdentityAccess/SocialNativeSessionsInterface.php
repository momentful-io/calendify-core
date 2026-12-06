<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\SessionAuthentication;
use SensitiveParameter;

/** Optional social capability of the same current native family lifecycle. */
interface SocialNativeSessionsInterface extends NativeSessionsInterface
{
    /** @return list<Dto\SocialProviderView> */
    public function socialProviders(): array;

    public function socialFlow(string $provider): Value\Social\SocialFlow;

    public function socialBegin(
        string $provider,
        Value\Network\ClientAddress $address,
        ?Dto\CaptchaAnswer $captcha = null,
    ): string;

    public function socialComplete(
        string $provider,
        #[SensitiveParameter] string $code,
        Value\Network\ClientAddress $address,
    ): SessionAuthentication;
}
