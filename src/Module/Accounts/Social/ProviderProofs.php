<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\AccountLoginMethods;
use Calendify\Core\Api\IdentityAccess\Dto\LinkedProviderMethod;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderProofGrant;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\ProviderProofInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialAccountBrowserProvider;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use Calendify\Core\Shared\Security\SecurityLimits;
use DomainException;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Core coordinates a fresh maintained-client exchange outside retryable SQL work.
 * Typed actor/method/proof/purpose/transport values and the shared workflow/limiter describe this one boundary.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ProviderProofs implements ProviderProofInterface
{
    private SocialProviders $providers;

    /** @param iterable<SocialBrowserProvider> $providers */
    public function __construct(
        private ProviderProofWorkflow $workflow,
        private SecurityLimits $limits,
        private ClockInterface $clock,
        iterable $providers,
    ) {
        $this->providers = new SocialProviders($providers);
    }

    public function loginMethods(AuthenticatedAccount $actor): AccountLoginMethods
    {
        return $this->workflow->withLoginMethods($actor, function (array $account, array $links): AccountLoginMethods {
            $configured = $this->providers->all();
            $password = null !== $account['password_hash'];
            $methods = [];
            foreach ($links as $link) {
                $key = (string) $link['provider_key'];
                $provider = $configured[$key] ?? null;
                $methods[] = new LinkedProviderMethod(
                    Identity::fromBytes((string) $link['public_uuid']),
                    $key,
                    $provider?->type(),
                    null !== $provider,
                    !$password && $provider instanceof SocialAccountBrowserProvider,
                );
            }

            return new AccountLoginMethods((string) $account['version'], $password, $methods);
        });
    }

    public function begin(
        AuthenticatedAccount $actor,
        Identity $link,
        SensitiveAccountAction $purpose,
        string $expectedVersion,
        ClientAddress $address,
    ): string {
        $this->limits->sensitiveAccount($address, (string) $actor->id);
        $attempt = $this->workflow->begin(
            $actor,
            $link,
            $purpose,
            $expectedVersion,
            $this->clock->now(),
            function (string $key): void {
                $this->provider($key);
            },
        );

        return $this->provider($attempt->binding->provider)->authorizationForAccount(
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            $attempt->token->reveal(),
        )->url();
    }

    private function provider(string $key): SocialAccountBrowserProvider
    {
        $provider = $this->providers->get($key);
        if (!$provider instanceof SocialAccountBrowserProvider) {
            throw new OperationFailed(
                'social.account_proof_unavailable',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $provider;
    }

    public function complete(
        string $provider,
        #[SensitiveParameter] string $code,
        ClientAddress $address,
        ?AuthenticatedAccount $currentActor = null,
    ): ProviderProofGrant {
        $this->workflow->assertReady();
        try {
            $this->limits->loginAddress($address);
            $configured = $this->provider($provider);
            $authorization = $configured->pendingAuthorization();
            if (!$authorization->reauthentication() || $authorization->signupAdmitted()
                || '' === $authorization->accountIntent()) {
                throw new OperationFailed(
                    'account.reauthentication_failed',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $token = ProviderReauthenticationToken::parse($authorization->accountIntent());
            $attempt = $this->workflow->pending($token, $provider, $this->clock->now(), $currentActor);
            $identity = $configured->identity($code, $authorization);

            return $this->workflow->prove($attempt, $identity, $this->clock->now());
        } catch (LimitExceeded $failure) {
            $this->workflow->failed('limited', $this->clock->now());
            throw $failure;
        } catch (DomainException|InvalidArgumentException) {
            $this->workflow->failed('invalid', $this->clock->now());
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }
}
