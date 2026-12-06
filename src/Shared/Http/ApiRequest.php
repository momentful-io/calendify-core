<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Host\AuditCorrelationInterface as AuditCorrelation;
use Calendify\Core\Api\Host\RequestLimitsInterface as RequestLimits;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Shared\Json\StrictJson;
use InvalidArgumentException;
use SensitiveParameter;
use stdClass;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/** Bound input and request/finish lifetime on the Core connection. Clear audit correlation on every exit.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ApiRequest implements EventSubscriberInterface
{
    public function __construct(
        private ApiContext $context,
        private RequestLimits $limits,
        private AuditCorrelation $audit,
        private MediaPolicy $mediaPolicy = new MediaPolicy(),
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['prepare', 16], KernelEvents::FINISH_REQUEST => ['finish', -1024]];
    }

    public function prepare(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()) {
            return;
        }
        if (!$this->context->matches($request)) {
            return;
        }
        $request->attributes->set('_calendify_previous_audit_correlation', $this->audit->auditCorrelation());
        $this->audit->setAuditCorrelation(null);
        $correlation = bin2hex(random_bytes(16));
        $request->attributes->set('_calendify_start', hrtime(true));
        $request->attributes->set('_calendify_correlation', $correlation);
        $this->audit->setAuditCorrelation($correlation);
        $this->limits->api(new ClientAddress($request->getClientIp() ?? ''));
        if (\in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)
            || ($request->isMethod('DELETE') && '' === $request->getContent())) {
            return;
        }
        $this->prepareBody($request);
    }

    private function prepareBody(Request $request): void
    {
        $body = $request->getContent();
        $maximum = 'calendify_media_upload' === $request->attributes->get('_route')
            ? 4 * (int) ceil($this->mediaPolicy->maxOriginalBytes / 3) + 65536
            : (\in_array($request->attributes->get('_route'), [
                'calendify_entry_update',
                'calendify_collection_update',
                'calendify_publication_delete',
                'calendify_import_run_begin',
                'calendify_import_run_advance',
                'calendify_import_run_preview',
                'calendify_import_run_complete',
            ], true) ? 16777216 : 1048576);
        if (\strlen($body) > $maximum) {
            throw new HttpException(413, 'request.too_large');
        }
        if ('json' === $request->getContentTypeFormat()
            || 'application/merge-patch+json' === strtolower(
                trim(explode(';', $request->headers->get('Content-Type') ?? '')[0]),
            )) {
            $value = $this->jsonObject($body, $maximum);
            if (property_exists($value, 'payload')) {
                $request->attributes->set('_calendify_payload', $value->payload);
            }
        } elseif ('xml' === $request->getContentTypeFormat() && preg_match('/<!DOCTYPE|<!ENTITY/i', $body)) {
            throw new InvalidInput('request.xml_entities_forbidden');
        }
    }

    private function jsonObject(#[SensitiveParameter] string $body, int $maximum): stdClass
    {
        try {
            $value = (new StrictJson($maximum))->decode($body);
        } catch (InvalidArgumentException $failure) {
            if ('json.invalid' === $failure->getMessage()) {
                throw new HttpException(400, 'request.invalid');
            }
            throw $failure;
        }

        return $value instanceof stdClass ? $value : throw new InvalidInput('request.object_required');
    }

    /** Core SQL audit scope ends after normal/error response handling, including uncaught failures. */
    public function finish(FinishRequestEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest()
            && $request->attributes->has('_calendify_previous_audit_correlation')) {
            $previous = $request->attributes->get('_calendify_previous_audit_correlation');
            $this->audit->setAuditCorrelation(\is_string($previous) ? $previous : null);
            $request->attributes->remove('_calendify_previous_audit_correlation');
        }
    }
}
