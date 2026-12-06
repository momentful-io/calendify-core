<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Publishing\ProgrammeReaderInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\ProgrammeOutlineQueryInput;
use Calendify\Core\Module\Catalogue\Http\Resource\ProgrammeOutlineResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProviderInterface<ProgrammeOutlineResource> */
final readonly class ProgrammeOutlineProvider implements ProviderInterface
{
    public function __construct(private ApiContext $context, private ?ProgrammeReaderInterface $reader = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ProgrammeOutlineResource {
        if (null === $this->reader) {
            throw new HttpException(503, 'capability.unavailable');
        }
        $this->context->request()->attributes->set('_calendify_private_read', true);
        $query = ProgrammeOutlineQueryInput::from($this->context->request());

        return ProgrammeOutlineResource::from(
            $this->reader->read(
                $this->context->actor(),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
                $query,
            ),
        );
    }
}
