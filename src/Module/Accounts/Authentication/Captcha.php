<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaChallenge;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaPresentation;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaStore;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaState;
use Calendify\Core\Module\Accounts\Configuration\CaptchaConfiguration;
use Calendify\Core\Shared\Security\SecurityLimits;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Apply current installation policy to an independent requester, purpose and single consumed attempt.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class Captcha implements CaptchaInterface
{
    public function __construct(
        private CaptchaConfiguration $configuration,
        private CaptchaStore $store,
        private CaptchaPresentation $presentation,
        private ClockInterface $clock,
        private SecurityLimits $limits,
        #[SensitiveParameter] private string $key,
    ) {
        if (\strlen($key) < 32) {
            throw new InvalidInput(
                'captcha.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    public function issue(CaptchaPurpose $purpose, ClientAddress $address, string $locale = 'en'): CaptchaChallenge
    {
        if (!$this->required($purpose)) {
            throw new OperationFailed('captcha.not_enabled');
        }
        $this->limits->captchaIssue($address);
        $locale = 'de' === strtolower(explode('-', $locale)[0]) ? 'de' : 'en';
        $digits = '';
        for ($index = 0; $index < 6; ++$index) {
            $digits .= (string) random_int(0, 9);
        }
        $id = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = $this->clock->now()->modify('+' . $this->configuration->lifetimeSeconds . ' seconds');
        $this->store->put(
            hash('sha256', $id),
            new CaptchaState(
                $purpose->value, $expires->getTimestamp(), $address->digest($this->key),
                $this->answerHash($id, $digits), $this->presentation->render($digits, $locale),
            ),
            $this->clock
                ->now()->getTimestamp(),
        );

        return new CaptchaChallenge($id, $purpose, $expires, $locale);
    }

    public function required(CaptchaPurpose $purpose): bool
    {
        return $this->configuration->required($purpose);
    }

    private function answerHash(string $challenge, #[SensitiveParameter] string $answer): string
    {
        return hash_hmac('sha256', "captcha.answer/1\0" . $challenge . "\0" . $answer, $this->key);
    }

    public function media(string $challenge, ClientAddress $address): ?array
    {
        $this->limits->captchaResource($address);
        if (!$this->identifier($challenge)) {
            return null;
        }
        $state = $this->store->peek(hash('sha256', $challenge));
        if (null === $state
            || $state->expiresAt <= $this->clock
                ->now()->getTimestamp()
            || !hash_equals($state->requester, $address->digest($this->key))) {
            return null;
        }

        return ['bytes' => $state->media->image, 'type' => 'image/png'];
    }

    private function identifier(string $id): bool
    {
        return (bool) preg_match('/\A[A-Za-z0-9_-]{43}\z/', $id);
    }

    public function verify(CaptchaPurpose $purpose, ?CaptchaAnswer $answer, ClientAddress $address): void
    {
        if (!$this->required($purpose)) {
            return;
        }
        $this->limits->captchaAnswer($address);
        if (null === $answer || !$this->identifier($answer->challenge)) {
            throw new OperationFailed(
                'captcha.invalid_or_expired',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'captcha.invalid_or_expired',
            );
        }
        $expected = $this->store->take(
            hash('sha256', $answer->challenge),
            $purpose->value,
            $address->digest($this->key),
            $this->clock
                ->now()->getTimestamp(),
        );
        if (null === $expected || !preg_match('/\A[0-9]{6}\z/', $answer->answer)
            || !hash_equals(
                $expected,
                $this->answerHash($answer->challenge, $answer->answer),
            )) {
            throw new OperationFailed(
                'captcha.invalid_or_expired',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'captcha.invalid_or_expired',
            );
        }
    }
}
