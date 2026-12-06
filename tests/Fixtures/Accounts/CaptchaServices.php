<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaPresentation;
use Calendify\Core\Module\Accounts\Authentication\Captcha;
use Calendify\Core\Module\Accounts\Authentication\LocalCaptchaPresentation;
use Calendify\Core\Module\Accounts\Configuration\CaptchaConfiguration;
use Calendify\Core\Module\Accounts\Persistence\FileCaptchaStore;
use Calendify\Core\Shared\Security\PrivateSecurityDirectory;
use Calendify\Core\Shared\Security\SecurityLimits;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Synthetic CAPTCHA test subjects, shipped with tests and excluded from production dependency autoload. */
final class CaptchaServices
{
    /** @param array<string,int> $limits
     * @param list<string> $excludedDirectories
     */
    public static function create(
        #[SensitiveParameter] string $directory,
        #[SensitiveParameter] string $key,
        ClockInterface $clock,
        CaptchaConfiguration $configuration = new CaptchaConfiguration(),
        array $limits = [],
        array $excludedDirectories = [],
        ?CaptchaPresentation $presentation = null,
    ): CaptchaInterface {
        return new Captcha(
            $configuration,
            new FileCaptchaStore(new PrivateSecurityDirectory($directory, $excludedDirectories)),
            $presentation ?? new LocalCaptchaPresentation(),
            $clock,
            new SecurityLimits($directory, $key, $limits, $excludedDirectories),
            $key,
        );
    }
}
