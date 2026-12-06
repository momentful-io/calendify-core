<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Registration;

use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\RegistrationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\ConfirmationDelivery;
use Calendify\Core\Shared\Security\SecurityLimits;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/** Shared Core operations for in-process, CLI and HTTP adapters.
 * Eight actual workflow collaborators plus public values compose validation,
 * CAPTCHA/rate admission, one SQL request and commit-before-mail delivery.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Registration implements RegistrationInterface
{
    public function __construct(
        private RegistrationWorkflow $workflow,
        private RegistrationConfirmation $confirmation,
        private PasswordHasherInterface $hasher,
        private ClockInterface $clock,
        private RegistrationPolicy $policy,
        private ConfirmationDelivery $delivery,
        private SecurityLimits $limits,
        private ?CaptchaInterface $captcha = null,
    ) {}

    /** Generic accepted result for existing/live/protected key conflicts. No account lookup is exposed. */
    public function request(#[SensitiveParameter] RegistrationInput $input, ClientAddress $address): void
    {
        $this->workflow->assertAvailable();
        $keys = $this->policy->validate($input);
        $this->limits->registration($address, $keys['email']);
        $this->captcha?->verify(CaptchaPurpose::Registration, $input->captcha, $address);
        $hash = $this->hasher->hash($input->password());
        $message = $this->workflow->request($input, $keys, $hash, $this->clock->now());
        if (null !== $message) {
            $this->delivery->send($message);
        }
    }

    public function confirm(#[SensitiveParameter] string $token, ClientAddress $address): Identity
    {
        $this->limits->confirmation($address);

        return $this->confirmation->consume(ConfirmationToken::parse($token), $this->clock->now());
    }

    public function resend(
        #[SensitiveParameter] string $email,
        ClientAddress $address,
        #[SensitiveParameter] ?CaptchaAnswer $captcha = null,
    ): void {
        $this->workflow->assertAvailable();
        $this->policy->assertEnabled();
        $key = $this->policy->emailKey($email);
        $this->limits->registration($address, $key);
        $this->captcha?->verify(CaptchaPurpose::Registration, $captcha, $address);
        $message = $this->workflow->resend($key, $this->clock->now());
        if (null !== $message) {
            $this->delivery->send($message);
        }
    }
}
