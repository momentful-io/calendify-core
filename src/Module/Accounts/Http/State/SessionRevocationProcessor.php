<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\HumanAccessInterface as HumanAccess;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed, null> */
final readonly class SessionRevocationProcessor implements ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?HumanAccess $access = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        if (null === $this->access) {
            throw new HttpException(503, 'capability.unavailable');
        }
        $this->context->unconditional();
        if ('' !== $this->context->request()->getContent() || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        if ('calendify_api_session_logout_all' === $operation->getName()) {
            $this->access->logoutEverywhere($actor);
        } else {
            $this->access->logout($actor);
        }

        return null;
    }
}
