<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Calendify\Core\Api\Exception\AccessDenied;
use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\Temporal\Exception\ExportLimitExceeded;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;
use InvalidArgumentException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializationException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Throwable;

/** Translate exceptions to controlled public codes without serializing exception bodies or parameters.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ApiErrors implements EventSubscriberInterface
{
    public function __construct(private ApiContext $context, private Problems $problems) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['respond', 64]];
    }

    public function respond(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->context->matches($request)) {
            return;
        }
        $failure = $event->getThrowable();
        $request->attributes->set('_calendify_failure_class', $failure::class);
        [$status, $code] = $this->itemProblem($failure);
        if ($failure instanceof DomainException && 'write.precondition_failed' === $code
            && '*' === trim(
                $request->headers->get('If-Match') ?? '',
            )) {
            // Existence was checked; Core's stronger CAS detected a concurrent state conflict.
            [$status, $code] = [409, 'write.conflict'];
        }
        $detail = match (true) {
            $failure instanceof ExportLimitExceeded => 'The complete export exceeds the configured limit of '
                . $failure->limit . ' items. Narrow dateFrom/dateUntil or selection filters and request it again.',
            'export.scope_bounds_required'
            === $code => 'Choose explicit dateFrom and dateUntil values for this export.',
            default => null,
        };
        $response = $this->problems->response($status, $code, $request, $this->fields($failure), $detail);
        $retryAfter = $this->retryAfter($failure, $status, $code);
        if (null !== $retryAfter) {
            $response->headers->set('Retry-After', $retryAfter);
        }
        if ($failure instanceof HttpExceptionInterface && isset($failure->getHeaders()['Allow'])) {
            $response->headers->set('Allow', $failure->getHeaders()['Allow']);
        }
        $event->setResponse($response);
    }

    /** Same closed public error profile for independent bulk outcomes and whole responses.
     * @return array{int,string}
     */
    public function itemProblem(Throwable $failure): array
    {
        if ($failure instanceof Failure) {
            return [
                match ($failure->kind()) {
                    FailureKind::InvalidInput => 422,
                    FailureKind::Authentication => 401,
                    FailureKind::AccessDenied => 403,
                    FailureKind::NotFound => 404,
                    FailureKind::Precondition => 412,
                    FailureKind::RateLimited => 429,
                    FailureKind::Conflict => 409,
                    FailureKind::Unavailable, FailureKind::Incomplete => 503,
                    FailureKind::Internal => 500,
                },
                $failure->publicCode(),
            ];
        }
        if ($failure instanceof NotEncodableValueException) {
            return [400, 'request.invalid'];
        }

        return $this->classification($failure);
    }

    /** @return array{int, string} */
    private function classification(Throwable $failure): array
    {
        if ($failure instanceof LimitExceeded) {
            return [429, 'request.rate_limited'];
        }
        if ($failure instanceof HttpExceptionInterface) {
            return [
                $failure->getStatusCode(),
                match ($failure->getStatusCode()) {
                    401 => 'authentication.required',
                    403 => 'access.denied',
                    404 => 'resource.not_found',
                    412 => 'write.precondition_failed',
                    428 => 'write.precondition_required',
                    413 => 'request.too_large',
                    503 => 'capability.unavailable',
                    default => 'request.invalid',
                },
            ];
        }
        if ($failure instanceof AccessDeniedException) {
            return [403, 'access.denied'];
        }
        if ($failure instanceof UniqueConstraintViolationException) {
            return [409, 'write.conflict'];
        }
        if ($failure instanceof InvalidArgumentException || $failure instanceof SerializationException) {
            return [422, 'request.invalid'];
        }
        if ($failure instanceof DomainException) {
            return [409, 'operation.refused'];
        }

        return [500, 'internal.error'];
    }

    /** @return list<string> */
    private function fields(Throwable $failure): array
    {
        return $failure instanceof AccessDenied || $failure instanceof InvalidInput ? $failure->fields : [];
    }

    private function retryAfter(Throwable $failure, int $status, string $code): ?string
    {
        if ($failure instanceof LimitExceeded) {
            return (string) max(1, $failure->retryAfter->getTimestamp() - time());
        }

        return 503 === $status && 'evaluation.incomplete' === $code ? '1' : null;
    }
}
