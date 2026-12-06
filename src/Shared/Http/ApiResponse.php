<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class ApiResponse implements EventSubscriberInterface
{
    public function __construct(private ApiContext $context, private LoggerInterface $logger) {}

    public static function getSubscribedEvents(): array
    {
        // Before Symfony strips HEAD content; the Core REST API serializes HEAD like GET.
        return [KernelEvents::RESPONSE => ['finish', 16]];
    }

    public function finish(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || true === $request->attributes->get('_calendify_serving_refused')
            || !$this->context->matches($request)) {
            return;
        }
        $response = $event->getResponse();
        $actor = $this->context->actor();
        $this->cache($request, $response, null !== $actor);
        $this->headers($request, $response);
        $this->log($request, $response);
    }

    private function cache(Request $request, Response $response, bool $authenticated): void
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        if (!$response->isSuccessful()) {
            return;
        }
        $tag = $request->attributes->get('_calendify_write_etag');
        if (!$request->isMethodCacheable()) {
            if (is_string($tag)) {
                $response->setEtag($tag);
            }
            $location = $request->attributes->get('_calendify_content_location');
            if (is_string($location)) {
                $response->headers->set('Content-Location', $location);
            }

            return;
        }
        $version = $request->attributes->get('_calendify_version');
        if (!\is_string($tag) && !\is_string($version)) {
            return;
        }
        if (\is_string($tag)) {
            $tag = EntityTags::readTag(
                $tag,
                $response->headers->get('Content-Type') ?? '',
                (string) $response->getContent(),
            );
        } else {
            $tag = '"' . hash(
                'sha256',
                ($response->headers->get('Content-Type') ?? '') . "\0" . (string) $response->getContent(),
            ) . '"';
            if (!$authenticated) {
                $response->headers->set('Cache-Control', 'public, no-cache, must-revalidate');
            }
        }
        $response->setEtag($tag);
        $this->conditional($request, $response, $tag);
    }

    private function conditional(Request $request, Response $response, string $tag): void
    {
        $match = $request->headers->get('If-Match');
        if (null !== $match && !EntityTags::matches($match, $tag)) {
            throw new HttpException(412, 'write.precondition_failed');
        }
        $none = $request->headers->get('If-None-Match');
        if (null !== $none && EntityTags::matches($none, $tag, true)) {
            $response->setNotModified();
        }
    }

    private function headers(Request $request, Response $response): void
    {
        $location = $request->attributes->get('_calendify_location');
        if (201 === $response->getStatusCode() && \is_string($location)) {
            $response->headers->set('Location', $location);
        }
        $response->setVary(['Accept', 'Authorization'], false);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $correlation = $request->attributes->get('_calendify_correlation');
        if (\is_string($correlation)) {
            $response->headers->set('X-Correlation-ID', $correlation);
        }
    }

    /** Structured request metadata; never payloads, tokens, URL parameters or private text. */
    private function log(Request $request, Response $response): void
    {
        $correlation = $request->attributes->get('_calendify_correlation');
        $start = $request->attributes->get('_calendify_start');
        $actor = $this->context->actor();
        $metadata = [
            'actor' => null === $actor ? null : (string) $actor->id,
            'route' => $request->attributes->get('_route'),
            'method' => $request->getMethod(),
            'status' => $response->getStatusCode(),
            'correlation' => $correlation,
            'elapsed_ms' => \is_int($start) ? (hrtime(true) - $start) / 1000000 : null,
        ];
        $failureClass = $request->attributes->get('_calendify_failure_class');
        if ($response->isServerError() && \is_string($failureClass)) {
            $metadata['failure_class'] = $failureClass;
        }
        $this->logger->log(
            $response->isServerError() ? 'error' : 'info',
            'calendify.api.request route={route} method={method} status={status} correlation={correlation} elapsed_ms={elapsed_ms}',
            $metadata,
        );
    }
}
