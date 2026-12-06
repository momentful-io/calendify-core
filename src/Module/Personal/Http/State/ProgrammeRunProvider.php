<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\ProgrammeRunsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeRunPageResource;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeRunResource;
use Calendify\Core\Shared\Http\ApiContext;

/** @implements ProviderInterface<ProgrammeRunResource|ProgrammeRunPageResource> */
final readonly class ProgrammeRunProvider implements ProviderInterface
{
    public function __construct(private ProgrammeRunsInterface $runs, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ProgrammeRunResource
    |ProgrammeRunPageResource
    {
        $query = $this->query(isset($uriVariables['id']));
        $actor = $this->context->actor(true);
        $locale = $query['locale'] ?? 'en';
        if (isset($uriVariables['id'])) {
            return ProgrammeRunResource::from(
                $this->runs->get($actor, Identity::fromString((string) $uriVariables['id']), $locale),
            );
        }

        return ProgrammeRunPageResource::from(
            $this->runs->page(
                $actor,
                $locale,
                isset($query['after']) ? Identity::fromString($query['after']) : null,
                (int) ($query['limit'] ?? 25),
                isset($query['programme']) ? Identity::fromString($query['programme']) : null,
            ),
        );
    }

    /** @return array<string,string> */
    private function query(bool $item): array
    {
        $query = $this->context->request()->query->all();
        $allowed = $item ? ['locale'] : ['locale', 'after', 'limit', 'programme'];
        if ([] !== array_diff(array_keys($query), $allowed)) {
            throw new InvalidInput('request.invalid');
        }
        $strings = [];
        foreach ($query as $key => $value) {
            if (!\is_string($value)) {
                throw new InvalidInput('request.invalid');
            }
            $strings[$key] = $value;
        }
        $strings += ['locale' => 'en', 'limit' => '25'];
        if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $strings['limit'])) {
            throw new InvalidInput('request.invalid');
        }

        return $strings;
    }
}
