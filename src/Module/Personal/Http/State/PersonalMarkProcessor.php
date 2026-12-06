<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\PersonalMarksInterface;
use Calendify\Core\Module\Personal\Http\Resource\PersonalMarkInput;
use Calendify\Core\Module\Personal\Http\Resource\PersonalMarkResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed,PersonalMarkResource> */
final readonly class PersonalMarkProcessor implements ProcessorInterface
{
    public function __construct(private PersonalMarksInterface $marks, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): PersonalMarkResource {
        if (!$data instanceof PersonalMarkInput || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        if ($data->includePublication) {
            $this->marks->clearFavorite($this->context->actor(true), $data->target(), true);
        } else {
            $this->marks->set($this->context->actor(true), $data->target(), $data->kind, $data->enabled);
        }

        return new PersonalMarkResource($data->enabled);
    }
}
