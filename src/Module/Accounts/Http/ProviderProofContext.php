<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\LinkedProvidersInterface;
use Calendify\Core\Api\IdentityAccess\ProviderProofInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\AccountLoginMethodsResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProviderProofStartInput;
use Calendify\Core\Module\Accounts\Http\Resource\SocialAuthorizationResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Bearer-owned commands; the anonymous browser holds only Core's opaque OAuth intent. */
final readonly class ProviderProofContext
{
    public function __construct(
        private ApiContext $context,
        private ?ProviderProofInterface $proofs = null,
        private ?LinkedProvidersInterface $links = null,
    ) {}

    public function loginMethods(): AccountLoginMethodsResource
    {
        $this->validate();
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $view = ($this->proofs ?? throw new HttpException(503, 'capability.unavailable'))->loginMethods(
            $this->context->actor(true),
        );
        $providers = [];
        foreach ($view->providers as $method) {
            $providers[] = [
                'id' => (string) $method->id,
                'provider' => $method->provider,
                'type' => $method->type,
                'enabled' => $method->enabled,
                'can_reauthenticate' => $method->canReauthenticate,
            ];
        }

        $available = [];
        foreach ($this->links?->available() ?? [] as $provider) {
            $available[] = ['key' => $provider->key, 'type' => $provider->type];
        }

        return new AccountLoginMethodsResource($view->version, $view->hasLocalPassword, $providers, $available);
    }

    private function validate(): void
    {
        $this->context->unconditional();
        if (!$this->context->request()->isSecure()) {
            throw new HttpException(400, 'request.https_required');
        }
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
    }

    public function begin(ProviderProofStartInput $input): SocialAuthorizationResource
    {
        $this->validate();
        $request = $this->context->request();
        if (!$request->hasSession() || true === $request->attributes->get('_stateless')) {
            throw new HttpException(503, 'capability.unavailable');
        }
        $proofs = $this->proofs ?? throw new HttpException(503, 'capability.unavailable');
        $purpose = SensitiveAccountAction::tryFrom($input->purpose) ?? throw new InvalidInput('request.invalid');

        return new SocialAuthorizationResource(
            $proofs->begin(
                $this->context->actor(true),
                Identity::fromString($input->link),
                $purpose,
                $input->expectedVersion,
                new ClientAddress($request->getClientIp() ?? ''),
            ),
        );
    }
}
