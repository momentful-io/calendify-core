<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\ProgrammeRunsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeRunResource;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeStartInput;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed,ProgrammeRunResource> */
final readonly class ProgrammeRunProcessor implements ProcessorInterface
{
    public function __construct(private ProgrammeRunsInterface $runs, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ProgrammeRunResource {
        if ([] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        $actor = $this->context->actor(true);
        if ($operation instanceof Delete) {
            return ProgrammeRunResource::from(
                $this->runs->end($actor, Identity::fromString((string) ($uriVariables['id'] ?? ''))),
            );
        }
        if (!$data instanceof ProgrammeStartInput) {
            throw new InvalidInput('request.invalid');
        }

        return ProgrammeRunResource::from(
            $this->runs->start(
                $actor,
                Identity::fromString($data->run),
                Identity::fromString($data->programme),
                $data->anchorDate,
                $data->timezone,
                $data->locale,
            ),
        );
    }
}
