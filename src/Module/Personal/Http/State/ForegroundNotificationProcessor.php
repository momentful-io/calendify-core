<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\ForegroundNotificationsInterface;
use Calendify\Core\Module\Personal\Http\Resource\ForegroundNotificationInput;
use Calendify\Core\Module\Personal\Http\Resource\ForegroundNotificationResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Read-only POST keeps the ephemeral private baseline out of URLs and access logs.
 * @implements ProcessorInterface<mixed,ForegroundNotificationResource>
 */
final readonly class ForegroundNotificationProcessor implements ProcessorInterface
{
    public function __construct(
        private ApiContext $context,
        private ?ForegroundNotificationsInterface $notifications = null,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ForegroundNotificationResource {
        $this->context->unconditional();
        $request = $this->context->request();
        if (!$data instanceof ForegroundNotificationInput || [] !== $request->query->all()
            || '' !== $request->server->get('QUERY_STRING', '')) {
            throw new InvalidInput('request.invalid');
        }
        $request->attributes->set('_calendify_private_read', true);
        $service = $this->notifications ?? throw new HttpException(503, 'notifications.unavailable');

        return ForegroundNotificationResource::from(
            $service->poll($this->context->actor(true), $data->known, $data->locale),
        );
    }
}
