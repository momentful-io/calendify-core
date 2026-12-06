<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface RegistrationInterface
{
    /** Generic accepted result for existing/live/protected key conflicts. No account lookup is exposed. */
    public function request(
        #[SensitiveParameter]
        RegistrationInput $input,
        Value\Network\ClientAddress $address,
    ): void;

    /** Generic accepted response; only a live eligible local reservation receives mail.
     * Identity, credentials and the original reservation deadline remain unchanged.
     */
    public function resend(
        #[SensitiveParameter] string $email,
        Value\Network\ClientAddress $address,
        #[SensitiveParameter] ?Dto\CaptchaAnswer $captcha = null,
    ): void;

    public function confirm(
        #[SensitiveParameter]
        string $token,
        Value\Network\ClientAddress $address,
    ): Identity;
}
