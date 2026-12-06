<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\LinkedProvidersInterface;
use Calendify\Core\Api\IdentityAccess\ProviderProofInterface;
use Calendify\Core\Api\IdentityAccess\SocialHumanAccessInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderLinkResultResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderProofResource;
use Calendify\Core\Module\Accounts\Http\Resource\SessionResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialAuthorizationResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialCompleteInput;
use Calendify\Core\Module\Accounts\Http\Resource\SocialProviderResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialProvidersResource;
use Calendify\Core\Module\Accounts\Http\Resource\SocialStartInput;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Anonymous OAuth transport. Core owns account proof, stable identity and API-family issuance.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class SocialContext
{
    public function __construct(
        private ApiContext $context,
        private ?SocialHumanAccessInterface $access = null,
        private ?CsrfTokenManagerInterface $csrf = null,
        private ?ProviderProofInterface $proofs = null,
        private ?LinkedProvidersInterface $links = null,
    ) {}

    public function providers(): SocialProvidersResource
    {
        $this->request();
        $this->noQuery();
        $providers = [];
        foreach ($this->access?->socialProviders() ?? [] as $provider) {
            $this->browser();
            $token = $this->csrf ?? throw new HttpException(503, 'capability.unavailable');
            $providers[] = new SocialProviderResource(
                $provider->key, $provider->type, $token
                ->getToken($this->purpose($provider->key))->getValue(),
                $provider->signupEnabled, $provider->signupEmailPolicy, $provider->signupCaptchaRequired,
            );
        }

        return new SocialProvidersResource($providers);
    }

    private function request(): Request
    {
        $request = $this->context->request();
        $this->context->unconditional();
        if (!$request->isSecure()) {
            throw new HttpException(400, 'request.https_required');
        }

        return $request;
    }

    private function noQuery(): void
    {
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
    }

    private function browser(): void
    {
        $request = $this->context->request();
        if (!$request->hasSession() || true === $request->attributes->get('_stateless')) {
            throw new HttpException(503, 'capability.unavailable');
        }
    }

    private function purpose(string $provider): string
    {
        return 'calendify.social.api.start.' . $provider;
    }

    public function begin(string $provider, SocialStartInput $input): SocialAuthorizationResource
    {
        $request = $this->request();
        $this->noQuery();
        $this->browser();
        $csrf = $this->csrf ?? throw new HttpException(503, 'capability.unavailable');
        if (!$csrf->isTokenValid(new CsrfToken($this->purpose($provider), $input->startToken()))) {
            throw new HttpException(403, 'access.denied');
        }
        $access = $this->access ?? throw new HttpException(503, 'capability.unavailable');

        return new SocialAuthorizationResource(
            $access->socialBegin($provider, new ClientAddress($request->getClientIp() ?? ''), $input->captcha()),
        );
    }

    public function complete(string $provider, ?SocialCompleteInput $input = null): SessionResource
    |ProviderProofResource
    |ProviderLinkResultResource
    {
        $request = $this->request();
        $this->browser();
        if (null !== $input) {
            $this->noQuery();
            // KnpU reads validated form/query parameters; JSON/XML DTOs are projected once into that form bag.
            $request->request->replace(['code' => $input->code(), 'state' => $input->state()]);
        }
        $parameters = null === $input ? $request->query->all() : $request->request->all();
        $code = $parameters['code'] ?? '';
        if (!\is_string($code) || !\is_string($parameters['state'] ?? null)) {
            throw new InvalidInput('request.invalid');
        }
        $access = $this->access ?? throw new HttpException(503, 'capability.unavailable');
        $flow = $access->socialFlow($provider);
        if (SocialFlow::AccountLink === $flow) {
            $result = ($this->links ?? throw new HttpException(503, 'capability.unavailable'))->complete(
                $provider,
                $code,
                new ClientAddress($request->getClientIp() ?? ''),
            );
            $this->csrf?->removeToken($this->purpose($provider));

            return new ProviderLinkResultResource((string) $result->link, $result->provider, $result->changed);
        }
        if (SocialFlow::AccountProof === $flow) {
            $grant = ($this->proofs ?? throw new HttpException(503, 'capability.unavailable'))->complete(
                $provider,
                $code,
                new ClientAddress($request->getClientIp() ?? ''),
            );
            $this->csrf?->removeToken($this->purpose($provider));

            return new ProviderProofResource(
                $grant->proof()->reveal(), $grant->purpose->value,
                $grant->expiresAt->format('Y-m-d\TH:i:s.uP'), $grant->accountVersion,
            );
        }
        $session = $access->socialComplete($provider, $code, new ClientAddress($request->getClientIp() ?? ''));
        $request->attributes->set('_calendify_authenticated_actor', (string) $session->actor->id);
        $this->csrf?->removeToken($this->purpose($provider));

        return new SessionResource(
            $session->access->reveal(), 'Bearer', $session->access->expiresAt->format('Y-m-d\TH:i:s.uP'),
            $session->refresh->reveal(), $session->refreshExpiresAt->format('Y-m-d\TH:i:s.uP'),
        );
    }
}
