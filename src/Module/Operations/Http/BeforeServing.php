<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Http;

use Calendify\Core\Api\Host\ServingAdmissionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/** After routing and before API preparation/firewall, scoped to explicitly owned route names. */
final readonly class BeforeServing implements EventSubscriberInterface
{
    /** @param list<string> $routePrefixes Trusted host route-name prefixes, never request-path policy. */
    public function __construct(
        private ServingAdmissionInterface $admission,
        private LoggerInterface $logger,
        private array $routePrefixes = ['calendify_'],
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['check', 28]];
    }

    public function check(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $route = $event->getRequest()->attributes->get('_route');
        if (!\is_string($route)
            || !array_any(
                $this->routePrefixes,
                static fn(string $prefix): bool => str_starts_with($route, $prefix),
            )) {
            return;
        }
        try {
            $this->admission->check();
        } catch (Throwable $failure) {
            $event->getRequest()->attributes->set('_calendify_serving_refused', true);
            $correlation = bin2hex(random_bytes(16));
            $this->logger->error('installation.serving_refused', [
                'failure_class' => $failure::class,
                'status' => 503,
                'method' => $event->getRequest()->getMethod(),
                'correlation' => $correlation,
            ]);
            $event->setResponse(new JsonResponse([
                'type' => 'about:blank',
                'title' => 'The application is temporarily unavailable.',
                'status' => 503,
                'code' => 'installation.unavailable',
                'correlationId' => $correlation,
            ], 503,
                [
                    'Content-Type' => 'application/problem+json',
                    'Cache-Control' => 'private, no-store',
                    'X-Correlation-ID' => $correlation,
                    'X-Content-Type-Options' => 'nosniff',
                ]));
        }
    }
}
