<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderLinkResult;
use Calendify\Core\Api\IdentityAccess\Dto\SocialProviderView;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\LinkedProvidersInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialAccountBrowserProvider;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use Calendify\Core\Shared\Security\SecurityLimits;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;
use InvalidArgumentException;
use SensitiveParameter;

/** Maintained-client orchestration outside retryable SQL; registry and limits are trusted host composition.
 * Typed human/method/proof/result and provider-capability values keep this one boundary explicit.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class LinkedProviders implements LinkedProvidersInterface
{
    private SocialProviders $providers;

    /** @param iterable<SocialBrowserProvider> $providers */
    public function __construct(
        private ProviderLinkWorkflow $workflow,
        private SecurityLimits $limits,
        iterable $providers,
    ) {
        $this->providers = new SocialProviders($providers);
    }

    public function available(): array
    {
        $choices = [];
        foreach ($this->providers->all() as $key => $provider) {
            if ($provider instanceof SocialAccountBrowserProvider) {
                $choices[] = new SocialProviderView($key, $provider->type());
            }
        }

        return $choices;
    }

    public function begin(
        AuthenticatedAccount $actor,
        string $provider,
        string $expectedVersion,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): string {
        $this->limits->sensitiveAccount($address, (string) $actor->id);
        $configured = $this->provider($provider);
        $attempt = $this->workflow->begin($actor, $provider, $expectedVersion, $password, $providerProof);

        return $configured
            ->authorizationForAccount(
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
    ): ProviderLinkResult {
        $this->workflow->assertReady();
        try {
            $this->limits->loginAddress($address);
            $configured = $this->provider($provider);
            $authorization = $configured->pendingAuthorization();
            if (!$authorization->reauthentication() || $authorization->signupAdmitted()
                || '' === $authorization->accountIntent()) {
                throw new OperationFailed('account.link_failed');
            }
            $attempt = $this->workflow->pending(
                ProviderReauthenticationToken::parse($authorization->accountIntent()),
                $provider,
                $currentActor,
            );
            $identity = $configured->identity($code, $authorization);

            return $this->workflow->complete($attempt, $identity);
        } catch (LimitExceeded $failure) {
            $this->workflow->failed('limited');
            throw $failure;
        } catch (UniqueConstraintViolationException) {
            $this->workflow->failed('invalid');
            throw new OperationFailed('account.provider_identity_in_use');
        } catch (DomainException|InvalidArgumentException) {
            $this->workflow->failed('invalid');
            throw new OperationFailed('account.link_failed');
        }
    }

    public function unlink(
        AuthenticatedAccount $actor,
        Identity $link,
        string $expectedVersion,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): void {
        $this->limits->sensitiveAccount($address, (string) $actor->id);
        $this->workflow->unlink($actor, $link, $expectedVersion, $password, $providerProof, $this->providers->keys());
    }
}
