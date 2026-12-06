<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use LogicException;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\RouteCollection;

/** Metadata/export can remain installed while the whole HTTP route import is disabled. */
final class ApiRoutes extends Loader
{
    public function __construct(private readonly bool $enabled, private readonly string $prefix)
    {
        parent::__construct();
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        if (!$this->enabled) {
            return new RouteCollection();
        }
        $routes = $this->import('.', 'api_platform');
        if (!$routes instanceof RouteCollection) {
            throw new LogicException('api.routes_unavailable');
        }

        $documentation = $routes->get('api_doc');
        foreach ($routes->all() as $name => $route) {
            if (!OwnedResources::contains($route->getDefault('_api_resource_class'))) {
                $routes->remove($name);
            }
        }
        if (null !== $documentation) {
            $documentation = clone $documentation;
            $documentation->setPath($this->prefix . $documentation->getPath());
            $routes->add('calendify_api_docs', $documentation);
        }

        return $routes;
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return 'calendify_api' === $type;
    }
}
