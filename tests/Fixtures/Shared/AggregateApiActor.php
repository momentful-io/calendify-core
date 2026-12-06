<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Module\Accounts\Http\Security\ApiPrincipal;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/** Test-only principal is set after the kernel resets services; no wire field is trusted. */
final readonly class AggregateApiActor implements EventSubscriberInterface
{
    public function __construct(private TokenStorageInterface $tokens) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['set', 40], KernelEvents::EXCEPTION => ['capture', 128]];
    }

    public function capture(ExceptionEvent $event): void
    {
        $event->getRequest()->attributes->set(
            '_synthetic_failure',
            $event->getThrowable()::class . ': ' . $event
                ->getThrowable()->getMessage(),
        );
    }

    public function set(RequestEvent $event): void
    {
        $actor = $event->getRequest()->attributes->get('_synthetic_api_actor');
        $this->tokens->setToken(
            $actor instanceof AuthenticatedAccount ? new PostAuthenticationToken(
                new ApiPrincipal($actor),
                'synthetic_transport',
                ['ROLE_CORE_CLIENT'],
            ) : null,
        );
    }
}
