<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Security;

use Calendify\Core\Api\Host\ApiAuthenticationInterface as ApiAccess;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\Problems;
use DomainException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/** Authenticate Core bearer tokens through the configured current-authority operation.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class BearerAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly ApiAccess $access,
        private readonly ApiContext $context,
        private readonly Problems $problems,
    ) {}

    public function supports(Request $request): bool
    {
        return $this->context->matches($request) && $request->headers->has('Authorization');
    }

    public function authenticate(Request $request): Passport
    {
        $header = $request->headers->get('Authorization') ?? '';
        $wire = \strlen($header) <= 4103 && preg_match('/\ABearer +([A-Za-z0-9_.-]+)\z/i', $header, $match) ? $match[1]
            : '';
        try {
            $actor = $this->access->authenticate($wire);
        } catch (DomainException) {
            throw new CustomUserMessageAuthenticationException('authentication.invalid');
        }
        $user = new ApiPrincipal($actor);

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn(): ApiPrincipal => $user),
        );
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->problems->response(401, 'authentication.invalid', $request);
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->problems->response(401, 'authentication.required', $request);
    }
}
