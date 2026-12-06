<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Architecture;

use Calendify\Core\Shared\Time\ViewerOrder;
use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/** Supported callers can construct and exchange public types without importing Core internals. */
final class PublicSignatureTest extends TestCase
{
    public function testSupportedNativeSignaturesUseOnlyPublicCoreTypes(): void
    {
        $root = __DIR__ . '/../../src';
        $violations = [];
        $checked = 0;
        foreach (['Api', 'Extension/Contract', 'Integration'] as $group) {
            $groupChecked = 0;
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $group, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                if (!$file->isFile() || 'php' !== $file->getExtension()) {
                    continue;
                }
                $relative = substr($file->getPathname(), \strlen($root) + 1, -4);
                $class = 'Calendify\\Core\\' . str_replace('/', '\\', $relative);
                self::assertTrue(
                    class_exists($class) || interface_exists($class) || enum_exists($class) || trait_exists($class),
                    $class,
                );
                $violations = [...$violations, ...$this->violations(new ReflectionClass($class))];
                ++$checked;
                ++$groupChecked;
            }
            self::assertGreaterThan(0, $groupChecked, $group);
        }
        self::assertGreaterThan(0, $checked);
        self::assertSame([], $violations, implode("\n", $violations));
    }

    /** @template T of object
     * @param ReflectionClass<T> $class
     *
     * @return list<string>
     */
    private function violations(ReflectionClass $class): array
    {
        $violations = [];
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            foreach ($method->getParameters() as $parameter) {
                foreach ($this->types($parameter->getType()) as $name) {
                    if ($this->privateCoreType($name)) {
                        $violations[] = $class->getName() . '::' . $method->getName() . '($' . $parameter->getName()
                            . ') -> ' . $name;
                    }
                }
            }
            foreach ($this->types($method->getReturnType()) as $name) {
                if ($this->privateCoreType($name)) {
                    $violations[] = $class->getName() . '::' . $method->getName() . '(): -> ' . $name;
                }
            }
        }
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            foreach ($this->types($property->getType()) as $name) {
                if ($this->privateCoreType($name)) {
                    $violations[] = $class->getName() . '::$' . $property->getName() . ' -> ' . $name;
                }
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private function types(?ReflectionType $type): array
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->isBuiltin() ? [] : [$type->getName()];
        }
        $names = [];
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $part) {
                $names = [...$names, ...$this->types($part)];
            }
        }

        return $names;
    }

    private function privateCoreType(string $name): bool
    {
        return str_starts_with($name, 'Calendify\\Core\\')
            && !str_starts_with($name, 'Calendify\\Core\\Api\\')
            && !str_starts_with($name, 'Calendify\\Core\\Extension\\Contract\\')
            && !str_starts_with($name, 'Calendify\\Core\\Integration\\Contract\\');
    }

    public function testGuardRejectsPrivateParametersReturnsAndPublicProperties(): void
    {
        $example = new class {
            public ?ViewerOrder $privateValue = null;

            public function accept(ViewerOrder $order): void {}

            protected function result(): ViewerOrder
            {
                throw new LogicException('Uncalled architecture example.');
            }
        };
        $violations = $this->violations(new ReflectionClass($example));
        self::assertCount(3, $violations);
        self::assertStringContainsString('::$privateValue', implode("\n", $violations));
        self::assertStringContainsString('::accept($order)', implode("\n", $violations));
        self::assertStringContainsString('::result():', implode("\n", $violations));
    }
}
