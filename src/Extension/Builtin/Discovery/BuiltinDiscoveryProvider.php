<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Discovery;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Extension\Contract\Discovery\AuthorizedDiscoveryContext;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryDefinition;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryPage;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryProvider;
use Calendify\Core\Extension\Contract\Discovery\SectionRequest;

/** Built-ins use exactly the installed-provider route and the existing Core query algorithms. */
final readonly class BuiltinDiscoveryProvider implements DiscoveryProvider
{
    public function __construct(private string $key, private string $sort, private ?string $personal = null)
    {
        if (!\in_array($sort, ['newest', 'popular', 'random'], true)) {
            throw new InvalidInput('discovery.invalid_builtin');
        }
    }

    /** @return list<self> */
    public static function defaults(): array
    {
        return [
            new self('calendify.recent', 'newest'),
            new self('calendify.popular', 'popular'),
            new self('calendify.random', 'random'),
            new self('calendify.programmes', 'newest'),
            new self('calendify.owned', 'newest', 'owned'),
            new self('calendify.subscriptions', 'newest', 'subscriptions'),
            new self('calendify.favorites', 'newest', 'favorites'),
        ];
    }

    public function describe(): DiscoveryDefinition
    {
        return new DiscoveryDefinition($this->key, requiresSeed: 'random' === $this->sort, personal: $this->personal);
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function read(AuthorizedDiscoveryContext $context, SectionRequest $request): DiscoveryPage
    {
        return $context->read($this->sort);
    }
}
