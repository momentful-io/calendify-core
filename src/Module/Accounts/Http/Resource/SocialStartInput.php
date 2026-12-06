<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use SensitiveParameter;

final readonly class SocialStartInput
{
    public function __construct(
        #[SensitiveParameter] private string $start_token,
        #[SensitiveParameter] private ?string $captcha_id = null,
        #[SensitiveParameter] private ?string $captcha_answer = null,
    ) {
        if (\strlen($start_token) > 512 || \strlen($captcha_id ?? '') > 128 || \strlen($captcha_answer ?? '') > 128
            || (null === $captcha_id) !== (null === $captcha_answer)) {
            throw new InvalidInput('request.invalid');
        }
    }

    public function captcha(): ?CaptchaAnswer
    {
        return null === $this->captcha_id ? null : new CaptchaAnswer($this->captcha_id, $this->captcha_answer ?? '');
    }

    public function startToken(): string
    {
        return $this->start_token;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}
