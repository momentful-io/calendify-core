<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Security;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Host\RequestLimitsInterface;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use SensitiveParameter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/** Durable, host-shared state. Directory and HMAC key must survive cache clear/deploy.
 * @internal
 */
final readonly class SecurityLimits implements RequestLimitsInterface
{
    private LimiterStorage $storage;
    private LockFactory $locks;
    private RateLimitPolicy $policy;

    /**
     * @param array<string, int> $limits Trusted positive installation limits
     * @param list<string> $excludedDirectories Host project/cache/log paths; never request input
     */
    public function __construct(
        string $directory,
        #[SensitiveParameter] private string $key,
        array $limits = [],
        array $excludedDirectories = [],
    ) {
        if (\strlen($key) < 32) {
            throw new InvalidInput(
                'security.invalid_storage_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
        $this->policy = new RateLimitPolicy($limits);
        $directory = (new PrivateSecurityDirectory($directory, $excludedDirectories))->value();
        $this->storage = new LimiterStorage(new FilesystemAdapter('calendify_security', 0, $directory . '/limits'));
        $this->locks = new LockFactory(new FlockStore($directory . '/locks'));
    }

    public function registration(ClientAddress $address, #[SensitiveParameter] string $emailKey): void
    {
        $this->consume('registration-global', 'installation');
        $this->consume('registration-address', $address->digest($this->key));
        $this->consume('registration-target', $this->target($emailKey));
    }

    private function consume(string $name, string $key): void
    {
        $result = $this->limiter($name, $key)->consume();
        if (!$result->isAccepted()) {
            throw new LimitExceeded($result->getRetryAfter());
        }
    }

    private function limiter(string $name, string $key): LimiterInterface
    {
        $entry = $this->policy->entry($name);

        return (new RateLimiterFactory([
            'id' => 'calendify-' . $name,
            'policy' => 'sliding_window',
            'limit' => $entry['limit'],
            'interval' => $entry['interval'],
        ], $this->storage, $this->locks))->create($key);
    }

    private function target(#[SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', "security-target.v1\0" . $value, $this->key);
    }

    public function confirmation(ClientAddress $address): void
    {
        $this->consume('confirmation-address', $address->digest($this->key));
    }

    public function resetRequest(ClientAddress $address, #[SensitiveParameter] string $emailKey): void
    {
        $this->consume('reset-address', $address->digest($this->key));
        $this->consume('reset-target', $this->target($emailKey));
    }

    public function resetConsumption(ClientAddress $address): void
    {
        $this->consume('reset-consumption', $address->digest($this->key));
    }

    public function sensitiveAccount(ClientAddress $address, string $owner): void
    {
        $this->consume('sensitive-address', $address->digest($this->key));
        $this->consume('sensitive-owner', $this->target($owner));
    }

    public function login(ClientAddress $address, #[SensitiveParameter] string $accountKey): void
    {
        $this->loginAddress($address);
        $this->loginAccount($accountKey);
    }

    public function loginAddress(ClientAddress $address): void
    {
        $this->consume('login-address', $address->digest($this->key));
    }

    public function loginAccount(#[SensitiveParameter] string $accountKey): void
    {
        $this->consume('login-account', $this->target($accountKey));
    }

    public function socialStart(ClientAddress $address): void
    {
        $this->consume('social-start-address', $address->digest($this->key));
    }

    public function loginSucceeded(#[SensitiveParameter] string $accountKey): void
    {
        $this->limiter('login-account', $this->target($accountKey))->reset();
    }

    public function api(ClientAddress $address): void
    {
        $this->consume('api-address', $address->digest($this->key));
    }

    public function client(ClientAddress $address, string $selector): void
    {
        $this->consume('client-address', $address->digest($this->key));
        $this->consume('client-credential', $this->target($selector));
    }

    public function clientSucceeded(string $selector): void
    {
        $this->limiter('client-credential', $this->target($selector))->reset();
    }

    public function refresh(ClientAddress $address, string $selector): void
    {
        $this->consume('refresh-address', $address->digest($this->key));
        $this->consume('refresh-token', $this->target($selector));
    }

    public function refreshSucceeded(string $selector): void
    {
        $this->limiter('refresh-token', $this->target($selector))->reset();
    }

    public function captchaIssue(ClientAddress $address): void
    {
        $this->consume('captcha-issue-address', $address->digest($this->key));
        $this->consume('captcha-issue-global', 'installation');
    }

    public function captchaResource(ClientAddress $address): void
    {
        $this->consume('captcha-resource-address', $address->digest($this->key));
    }

    public function captchaAnswer(ClientAddress $address): void
    {
        $this->consume('captcha-answer-address', $address->digest($this->key));
    }
}
