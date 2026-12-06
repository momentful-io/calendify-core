<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\PersonalMarksInterface;
use Calendify\Core\Module\Personal\Http\Resource\PersonalMarkInput;
use Calendify\Core\Module\Personal\Http\Resource\PersonalMarkResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<PersonalMarkResource> */
final readonly class PersonalMarkProvider implements ProviderInterface
{
    public function __construct(private PersonalMarksInterface $marks, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PersonalMarkResource
    {
        $query = $this->context->request()->query->all();
        if ([] !== array_diff(array_keys($query), ['publication', 'kind', 'series', 'originalKey', 'run', 'path'])) {
            throw new InvalidInput('request.invalid');
        }
        $values = [];
        foreach ($query as $key => $value) {
            if (!\is_string($value)) {
                throw new InvalidInput('request.invalid');
            }
            $values[$key] = $value;
        }
        $input = new PersonalMarkInput(
            (string) ($values['publication'] ?? ''),
            (string) ($values['kind'] ?? ''),
            false,
            $values['series'] ?? null,
            $values['originalKey'] ?? null,
            $values['run'] ?? null,
            $values['path'] ?? null,
        );

        return new PersonalMarkResource($this->marks->has($this->context->actor(true), $input->target(), $input->kind));
    }
}
