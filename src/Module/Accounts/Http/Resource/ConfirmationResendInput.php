<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use LogicException;
use SensitiveParameter;

final readonly class ConfirmationResendInput
{
    public function __construct(#[SensitiveParameter] private string $email, public ?CaptchaAnswer $captcha = null) {}

    public function email(): string
    {
        return $this->email;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('credential.serialization_forbidden');
    }
}
