<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http\Documentation;

use ApiPlatform\OpenApi\Model\Components;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use ReflectionMethod;

/** Document-local component ownership and reachable references; never changes host models. @internal */
final class OpenApiComponents
{
    private const GROUPS = [
        'schemas',
        'responses',
        'parameters',
        'examples',
        'requestBodies',
        'headers',
        'securitySchemes',
        'links',
        'callbacks',
        'pathItems',
        'mediaTypes',
    ];

    /** @param ArrayObject<string,mixed> $occupied */
    public static function available(string $preferred, ArrayObject $occupied): string
    {
        $name = $preferred;
        for ($suffix = 1; $occupied->offsetExists($name); ++$suffix) {
            $name = $preferred . 'Core' . $suffix;
        }

        return $name;
    }

    /** @param array<string,string> $references
     * @param array<string,string> $schemes
     */
    public static function operation(Operation $operation, array $references, array $schemes): Operation
    {
        $operation = self::responseContent($operation, $references);
        $body = $operation->getRequestBody();
        if (null !== $body) {
            $content = $body->getContent();
            if (null !== $content) {
                $operation = $operation->withRequestBody($body->withContent(self::rewrite($content, $references)));
            }
        }
        $parameters = $operation->getParameters();
        if (null !== $parameters) {
            $operation = $operation->withParameters(
                array_map(
                    static fn(Parameter $parameter) => $parameter->withSchema(
                        self::rewrite($parameter->getSchema(), $references),
                    ),
                    $parameters,
                ),
            );
        }
        $security = $operation->getSecurity();
        if (null !== $security) {
            $operation = $operation->withSecurity(array_map(static function ($requirement) use ($schemes) {
                $renamed = [];
                foreach ($requirement as $name => $scopes) {
                    $renamed[$schemes[$name] ?? $name] = $scopes;
                }

                return $requirement instanceof ArrayObject ? new ArrayObject($renamed) : $renamed;
            }, $security));
        }

        return $operation;
    }

    /** @param array<string,string> $references */
    private static function responseContent(Operation $operation, array $references): Operation
    {
        foreach ($operation->getResponses() ?? [] as $status => $response) {
            if ($response instanceof Response) {
                $content = $response->getContent();
                if (null !== $content) {
                    $operation = $operation->withResponse(
                        $status,
                        $response->withContent(self::rewrite($content, $references)),
                    );
                }
            }
        }

        return $operation;
    }

    /** @param array<array-key,mixed>|ArrayObject<array-key,mixed>|string|null $value
     * @param array<string,string> $references
     *
     * @return ($value is string ? string : ($value is null ? null : ($value is array ? array<array-key,mixed> : ArrayObject<array-key,mixed>)))
     */
    public static function rewrite(array|ArrayObject|string|null $value, array $references): array
    |ArrayObject
    |string
    |null
    {
        if (\is_string($value)) {
            return $references[$value] ?? $value;
        }
        if (null === $value) {
            return null;
        }
        $copy = $value instanceof ArrayObject ? clone $value : $value;
        foreach ($copy as $key => $item) {
            if (\is_array($item) || $item instanceof ArrayObject || \is_string($item)) {
                $copy[$key] = self::rewrite($item, $references);
            }
        }

        return $copy;
    }

    /** Keep exactly the transitive component closure of selected Core paths and their security requirements. */
    public static function scope(OpenApi $api): OpenApi
    {
        $needed = [];
        $queue = [...self::references($api->getPaths()), ...self::securityReferences($api)];
        while ([] !== $queue) {
            $entry = self::component($api->getComponents(), array_pop($queue));
            if (null === $entry || isset($needed[$entry['group']][$entry['name']])) {
                continue;
            }
            $needed[$entry['group']][$entry['name']] = $entry['value'];
            array_push($queue, ...self::references($entry['value']));
        }
        $scoped = new Components();
        foreach (self::GROUPS as $group) {
            if (isset($needed[$group])) {
                $scoped = $scoped->{'with' . ucfirst($group)}(new ArrayObject($needed[$group]));
            }
        }

        return $api->withComponents($scoped)->withSecurity([]);
    }

    /** Inspect only public documentation model getters, not application objects.
     * @return list<string>
     */
    private static function references(mixed $value): array
    {
        if (\is_string($value)) {
            return str_starts_with($value, '#/components/') ? [$value] : [];
        }
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        } elseif (is_object($value) && str_starts_with($value::class, 'ApiPlatform\\OpenApi\\')) {
            $value = self::modelProperties($value);
        }
        $result = [];
        foreach (\is_array($value) ? $value : [] as $item) {
            array_push($result, ...self::references($item));
        }

        return $result;
    }

    /** @return list<mixed> */
    private static function modelProperties(object $value): array
    {
        $properties = [];
        foreach (get_class_methods($value) as $method) {
            if (str_starts_with($method, 'get')
                && 0 === (new ReflectionMethod(
                    $value, $method,
                ))->getNumberOfRequiredParameters()) {
                $properties[] = $value->$method();
            }
        }

        return $properties;
    }

    /** @return list<string> */
    private static function securityReferences(OpenApi $api): array
    {
        $queue = [];
        foreach ($api->getPaths()->getPaths() as $path) {
            foreach (['Get', 'Put', 'Post', 'Delete', 'Options', 'Head', 'Patch', 'Trace'] as $method) {
                foreach ($path->{'get' . $method}()?->getSecurity() ?? [] as $requirement) {
                    foreach (array_keys((array) $requirement) as $name) {
                        $queue[] = '#/components/securitySchemes/' . $name;
                    }
                }
            }
        }

        return $queue;
    }

    /** @return array{group:string,name:string,value:mixed}|null */
    private static function component(Components $components, string $reference): ?array
    {
        if (!preg_match('~\A#/components/([A-Za-z]+)/(.+)\z~', $reference, $match)
            || !\in_array(
                $match[1],
                self::GROUPS,
                true,
            )) {
            return null;
        }
        $group = $match[1];
        $name = str_replace(['~1', '~0'], ['/', '~'], $match[2]);
        $values = $components->{'get' . ucfirst($group)}();

        return null !== $values && $values->offsetExists($name)
            ? ['group' => $group, 'name' => $name, 'value' => $values[$name]] : null;
    }
}
