<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\CategoryApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Http\CategoryPreconditions;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryInput;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProcessorInterface<mixed,CategoryResource|null> */
final readonly class CategoryProcessor implements ProcessorInterface
{
    public function __construct(
        private CategoryApiInterface $categories,
        private ApiContext $context,
        private CategoryPreconditions $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ?CategoryResource {
        $actor = $this->context->actor(true);
        if ($operation instanceof Delete && '' !== trim($this->context->request()->getContent())) {
            throw new InvalidInput('request.invalid');
        }
        if ([] !== $this->context->request()->query->all()
            || (!$operation instanceof Delete
                && !$data instanceof CategoryInput)) {
            throw new InvalidInput('request.invalid');
        }
        if ($operation instanceof Post) {
            $result = $this->categories->create(
                $actor,
                isset($uriVariables['publisher']) ? Identity::fromString((string) $uriVariables['publisher']) : null,
                $data->details->definition(),
            );
        } else {
            $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
            $version = $this->state->versionFor($id);
            if ($operation instanceof Delete) {
                $this->categories->delete($actor, $id, $version);

                return null;
            }
            $result = $this->categories->update($actor, $id, $version, $data->details->definition());
        }
        $this->state->expose($result);

        return CategoryResource::from($result);
    }
}
