<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\AccountErasureInterface;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Privacy\Http\Resource\ErasureConfirmationInput;
use Calendify\Core\Module\Privacy\Http\Resource\ErasureResultResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed,ErasureResultResource> */
final readonly class ErasureConfirmationProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?AccountErasureInterface $erasure = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ErasureResultResource {
        $api = $this->erasure ?? throw new HttpException(503, 'capability.unavailable');
        $this->context->unconditional();
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        if ($data instanceof ErasureConfirmationInput && $data->confirmed) {
            $actor = $this->context->actor(true);
            $result = $api->confirm(
                $actor,
                $data->password,
                new ClientAddress(
                    $this->context
                        ->request()->getClientIp() ?? '',
                ),
                $data->proof(),
            );

            return new ErasureResultResource($result->cleanupPending, $result->logRecorded);
        }
        throw new InvalidInput('request.invalid');
    }
}
