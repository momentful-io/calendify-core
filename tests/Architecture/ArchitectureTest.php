<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Architecture;

use ApiPlatform\Metadata\ApiResource;
use Calendify\Core\Shared\Http\OwnedResources;
use FilesystemIterator;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use SplFileInfo;

/** Guard the package boundary of the runtime parts, without a new architecture framework. */
final class ArchitectureTest extends TestCase
{
    /** @return list<string> */
    private function files(string $directory): array
    {
        $files = [];
        foreach (
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            ) as $file
        ) {
            if ($file instanceof SplFileInfo && 'php' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /** @return list<string> PHP names rather than comments, examples or arbitrary user-data strings. */
    private function names(string $file): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $nodes = $parser->parse((string) file_get_contents($file)) ?? [];
        $resolver = new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]));
        $nodes = $resolver->traverse($nodes);
        $visitor = new class extends NodeVisitorAbstract {
            /** @var list<string> */
            public array $names = [];

            public function enterNode(Node $node): ?Node
            {
                if ($node instanceof Name) {
                    $resolved = $node->getAttribute('resolvedName');
                    $this->names[] = $resolved instanceof Name ? $resolved->toString() : $node->toString();
                }

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($nodes);

        return array_values(array_unique($visitor->names));
    }

    public function testPhysicalDependencyDirectionAndSqlEncapsulation(): void
    {
        $source = __DIR__ . '/../../src';
        $violations = [];
        foreach ($this->files($source) as $file) {
            $path = substr($file, \strlen($source) + 1);
            // Public contracts must not depend on private implementation or on the database layer.
            $forbidden = \in_array(strtok($path, '/'), ['Api', 'Extension', 'Integration'], true) ? [
                'Calendify\\Core\\Module',
                'Calendify\\Core\\Orchestration',
                'Calendify\\Core\\Shared\\Security',
                'Calendify\\Core\\Shared\\Persistence',
                'Calendify\\Core\\Shared\\DependencyInjection',
                'Doctrine\\DBAL',
            ] : [];
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (\is_array($token) && \T_STRING === $token[0] && 'WeakMap' === $token[1]
                    && 'Module/Time/RelativeUnitMemo.php' !== $path) {
                    $violations[] = $path . ' uses hidden connection state';
                }
            }
            if ('Module/Time/RelativeUnitMemo.php' === $path) {
                $tokens = array_values(
                    array_filter(
                        token_get_all((string) file_get_contents($file)),
                        static fn($token): bool => !\is_array($token)
                            || !\in_array(
                                $token[0],
                                [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT],
                                true,
                            ),
                    ),
                );
                foreach ($tokens as $index => $token) {
                    if (\is_array($token) && \T_STATIC === $token[0]
                        && (!\is_array($tokens[$index + 1] ?? null)
                            || !\in_array(
                                $tokens[$index + 1][0],
                                [\T_FN, \T_FUNCTION, \T_DOUBLE_COLON],
                                true,
                            ))) {
                        $violations[] = $path . ' makes operation-local memo state static';
                    }
                }
            }
            if (!$this->persistence($path)) {
                foreach (token_get_all((string) file_get_contents($file)) as $token) {
                    if (\is_array($token) && \T_CONSTANT_ENCAPSED_STRING === $token[0]
                        && preg_match(
                            '/\b(?:SELECT\s|INSERT\s+INTO|UPDATE\s+[a-z_]+\s+SET|DELETE\s+FROM|JOIN\s+[a-z_]+|WHERE\s+[a-z_]+[.=]|[a-z]\.(?:id|kind|visibility|state|publisher_id|public_uuid|content_id)\s*(?:=|<>|IN\s*\(|IS\s))/i',
                            $token[1],
                        )) {
                        $violations[] = $path . ' contains concrete SQL or predicate rendering outside Persistence';
                    }
                }
            }
            foreach ($this->names($file) as $name) {
                if (('WeakMap' === $name && 'Module/Time/RelativeUnitMemo.php' !== $path)
                    || str_starts_with(
                        $name,
                        'Psr\\Container\\',
                    )) {
                    $violations[] = $path . ' uses hidden connection state or a runtime service locator';
                }
                foreach ($forbidden as $prefix) {
                    if ($name === $prefix || str_starts_with($name, $prefix . '\\')) {
                        $violations[] = $path . ' -> ' . $name;
                    }
                }
            }
        }
        self::assertSame([], $violations, implode("\n", $violations));
    }

    private function persistence(string $path): bool
    {
        return str_contains($path, '/Persistence/');
    }

    public function testPrivateModuleDependenciesRemainWithinReviewedResponsibilities(): void
    {
        $source = __DIR__ . '/../../src';
        $allowed = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/Shared/module-dependencies.json'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertSame([], $allowed['Access']);
        self::assertSame([], $allowed['Time']);
        $violations = [];
        $shared = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/Shared/shared-module-references.json'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        foreach ([...$this->files($source . '/Module'), ...$this->files($source . '/Shared')] as $file) {
            $path = substr($file, \strlen($source) + 1);
            $area = str_starts_with($path, 'Shared/') ? 'Shared' : explode('/', $path)[1];
            foreach ($this->names($file) as $name) {
                if (!str_starts_with($name, 'Calendify\\Core\\Module\\')) {
                    continue;
                }
                // Namespace imports are not class dependencies; concrete source declarations are.
                $targetFile = $source . '/' . str_replace('\\', '/', substr($name, \strlen('Calendify\\Core\\')))
                    . '.php';
                if (!is_file($targetFile)) {
                    continue;
                }
                $target = explode('\\', $name)[3];
                if ($target !== $area && !\in_array($target, $allowed[$area] ?? [], true)) {
                    $violations[] = $path . ' -> ' . $target;
                }
                if ('Shared' === $area) {
                    $case = $shared['src/' . $path] ?? null;
                    if (!\is_array($case) || '' === ($case['reason'] ?? '')
                        || !\in_array(
                            $name,
                            $case['targets'] ?? [],
                            true,
                        )) {
                        $violations[] = $path . ' has an unreviewed composition reference -> ' . $name;
                    }
                }
            }
        }
        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testEveryCoreApiResourceHasExplicitOwnership(): void
    {
        $root = __DIR__ . '/../../src/Module';
        $checked = [];
        foreach (glob($root . '/*/Http/Resource/*.php') ?: [] as $file) {
            $relative = substr($file, \strlen($root) + 1, -4);
            $class = 'Calendify\\Core\\Module\\' . str_replace('/', '\\', $relative);
            self::assertTrue(class_exists($class));
            $type = new ReflectionClass($class);
            if ([] !== $type->getAttributes(ApiResource::class, ReflectionAttribute::IS_INSTANCEOF)) {
                $checked[] = $class;
                self::assertTrue(OwnedResources::contains($class), $class);
            }
        }
        self::assertNotEmpty($checked);
        self::assertFalse(OwnedResources::contains(self::class));
    }

    public function testPublicTypesHavePurposeDescriptions(): void
    {
        $root = \dirname(__DIR__, 2);
        foreach (['Api', 'Extension/Contract', 'Integration/Contract'] as $group) {
            foreach ($this->files($root . '/src/' . $group) as $file) {
                $relative = substr($file, \strlen($root) + 1, -4);
                $class = 'Calendify\\Core\\' . str_replace('/', '\\', substr($relative, 4));
                self::assertTrue(
                    class_exists($class) || interface_exists($class) || enum_exists($class) || trait_exists($class),
                    $class,
                );
                $reflection = new ReflectionClass($class);
                self::assertNotFalse($reflection->getDocComment(), $class);
                if (str_contains($relative, '/Value/')) {
                    self::assertTrue(
                        $reflection->isEnum() || $reflection->isReadOnly(),
                        $class . ' must be an immutable domain value, not a stateless helper.',
                    );
                }
            }
        }
    }

    public function testOrdinaryPrivateWiringHasNoDuplicateLiteralDefinitions(): void
    {
        $root = \dirname(__DIR__, 2);
        $seen = [];
        $files = [
            ...$this->files($root . '/config/services'),
            $root . '/src/CalendifyCoreBundle.php',
            ...$this->files($root . '/src/Shared/DependencyInjection'),
        ];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all("/->set\\(\\s*\'([^\']+)\'\\s*,/", $source, $matches);
            foreach ($matches[1] as $id) {
                self::assertArrayNotHasKey($id, $seen, $id . ' is defined in two places');
                self::assertStringStartsWith('calendify.', $id);
                $seen[$id] = $file;
            }
            self::assertDoesNotMatchRegularExpression(
                '~->alias\(\s*\\\\?Calendify\\\\Core\\\\(?:Module|Shared|Orchestration)\\\\~',
                $source,
            );
        }
        self::assertNotEmpty($seen);
    }
}
