<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Clients;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\ClientAuthentication;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Shared\Security\SecurityLimits;
use DomainException;
use InvalidArgumentException;
use SensitiveParameter;

/** Verified machine exchange input; passwords/refresh actions/feed credentials never enter it.
 * @internal
 */
final readonly class ClientLogin
{
    public function __construct(private ClientLoginWorkflow $workflow, private SecurityLimits $limits) {}

    public function authenticate(#[SensitiveParameter] string $wire, ClientAddress $address): ClientAuthentication
    {
        $this->workflow->assertReady();
        try {
            $secret = ClientSecret::parse($wire);
        } catch (InvalidArgumentException) {
            $secret = null;
        }
        $selector = null === $secret ? 'invalid' : (string) $secret->selector;
        try {
            $this->limits->client($address, $selector);
        } catch (LimitExceeded $failure) {
            $this->workflow->failed('limited');
            throw $failure;
        }
        try {
            if (null === $secret) {
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $result = $this->workflow->authenticate($secret);
        } catch (DomainException $failure) {
            if ('authentication.invalid' !== $failure->getMessage()) {
                throw $failure;
            }
            $this->workflow->failed('invalid');
            throw $failure;
        }
        $this->limits->clientSucceeded($selector);

        return $result;
    }
}
