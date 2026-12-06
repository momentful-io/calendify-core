<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\SecurityScheme;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Shared\ProductMetadata;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Complete the generated document for Core operations while preserving unrelated host resources and components.
 * Each Core resource operation declares its shared building blocks in extraProperties['documentation']
 * (see Documentation\OperationCatalog); operation-specific text and parameters are on the resource itself.
 * Documentation grants no authority.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class OpenApiFactory implements OpenApiFactoryInterface
{
    public const string DECLARATION = 'x-calendify-documentation';

    private Documentation\OpenApiText $text;
    private Documentation\OperationDocumentation $documentation;

    public function __construct(
        private OpenApiFactoryInterface $inner,
        private string $prefix,
        private ?RequestStack $requests = null,
        ReadLimits $readLimits = new ReadLimits(),
    ) {
        $this->text = new Documentation\OpenApiText($readLimits);
        $this->documentation = new Documentation\OperationDocumentation(new Documentation\OperationCatalog($this->text));
    }

    public function __invoke(array $context = []): OpenApi
    {
        $api = ($this->inner)($context);
        $schemes = clone($api->getComponents()->getSecuritySchemes() ?? new ArrayObject());
        $schemeNames = [];
        foreach (['coreBearer', 'coreFeed'] as $name) {
            $schemeNames[$name] = Documentation\OpenApiComponents::available($name, $schemes);
        }
        $schemes[$schemeNames['coreBearer']] = new SecurityScheme(
            type: 'http',
            description: $this->text->get('transport.security.bearer.description'),
            scheme: 'bearer',
            bearerFormat: 'JWT',
        );
        $schemes[$schemeNames['coreFeed']] = new SecurityScheme(
            type: 'apiKey',
            description: $this->text->get('transport.security.privateFeed.description'),
            name: 'X-Calendify-Feed',
            in: 'header',
        );
        $api = $api->withComponents($api->getComponents()->withSecuritySchemes($schemes));
        $api = $api->withPaths(clone $api->getPaths());
        [$api, $references] = $this->calendarSchemas($api);
        foreach ($api->getPaths()->getPaths() as $uri => $path) {
            if (!str_starts_with($uri, $this->prefix . '/')) {
                continue;
            }
            foreach (['Get', 'Post', 'Put', 'Patch', 'Delete', 'Head', 'Options', 'Trace'] as $method) {
                $operation = $path->{'get' . $method}();
                if (null === $operation || true !== ($operation->getExtensionProperties()['x-calendify-core'] ?? false)) {
                    continue;
                }
                $path = $path->{'with' . $method}(
                    Documentation\OpenApiComponents::operation($this->document($operation), $references, $schemeNames),
                );
            }
            $api->getPaths()->addPath($uri, $path);
        }

        return $this->coreDocumentRequested($context) ? $this->coreDocument($api) : $api;
    }

    /** Apply the operation's declared building blocks, then insert configured limits into its text. */
    private function document(Operation $operation): Operation
    {
        $declaration = $operation->getExtensionProperties()[self::DECLARATION] ?? [];
        $operation = $this->documentation->apply($operation, \is_array($declaration) ? $declaration : []);
        if (null !== $operation->getSummary()) {
            $operation = $operation->withSummary($this->text->resolve($operation->getSummary()));
        }
        if (null !== $operation->getDescription()) {
            $operation = $operation->withDescription($this->text->resolve($operation->getDescription()));
        }

        return $this->withoutDeclaration($operation);
    }

    /** The declaration is internal; rebuild the operation without it. */
    private function withoutDeclaration(Operation $operation): Operation
    {
        $extensions = $operation->getExtensionProperties();
        unset($extensions[self::DECLARATION]);

        return new Operation(
            operationId: $operation->getOperationId(),
            tags: $operation->getTags(),
            responses: $operation->getResponses(),
            summary: $operation->getSummary(),
            description: $operation->getDescription(),
            externalDocs: $operation->getExternalDocs(),
            parameters: $operation->getParameters(),
            requestBody: $operation->getRequestBody(),
            callbacks: $operation->getCallbacks(),
            deprecated: $operation->getDeprecated(),
            security: $operation->getSecurity(),
            servers: $operation->getServers(),
            extensionProperties: $extensions,
        );
    }

    /** @return array{OpenApi,array<string,string>} */
    private function calendarSchemas(OpenApi $api): array
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3) . '/resources/openapi/calendar-page-1.schema.json');
        // The standalone response contract resolves locally; OpenAPI owns its component references.
        $document = json_decode(
            str_replace('#/$defs/', '#/components/schemas/Calendify', $source),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        $schemas = clone($api->getComponents()->getSchemas() ?? new ArrayObject());
        $references = [];
        $names = [];
        foreach (array_keys($document['$defs']) as $name) {
            $names[$name] = Documentation\OpenApiComponents::available('Calendify' . $name, $schemas);
            $references['#/components/schemas/Calendify' . $name] = '#/components/schemas/' . $names[$name];
            $schemas[$names[$name]] = []; // Reserve each name before resolving cross-references.
        }
        foreach ($document['$defs'] as $name => $schema) {
            $schemas[$names[$name]] = Documentation\OpenApiComponents::rewrite($schema, $references);
        }

        return [$api->withComponents($api->getComponents()->withSchemas($schemas)), $references];
    }

    /** @param array<string,mixed> $context */
    private function coreDocumentRequested(array $context): bool
    {
        return true === ($context['calendify_core'] ?? false)
            || 'calendify_api_docs' === $this->requests?->getCurrentRequest()?->attributes->get('_route');
    }

    /** A Core documentation request does not change the host's document dialect or paths. */
    private function coreDocument(OpenApi $api): OpenApi
    {
        $paths = new Paths();
        foreach ($api->getPaths()->getPaths() as $uri => $path) {
            $methods = [];
            foreach (
                [
                    'get' => $path->getGet(),
                    'put' => $path->getPut(),
                    'post' => $path->getPost(),
                    'delete' => $path->getDelete(),
                    'options' => $path->getOptions(),
                    'head' => $path->getHead(),
                    'patch' => $path->getPatch(),
                    'trace' => $path->getTrace(),
                ] as $method => $operation
            ) {
                if (null !== $operation
                    && true === ($operation->getExtensionProperties()['x-calendify-core'] ?? false)) {
                    $methods[$method] = $operation;
                }
            }
            if ([] !== $methods) {
                $paths->addPath(
                    $uri,
                    new PathItem(
                        summary: $path->getSummary(),
                        description: $path->getDescription(),
                        get: $methods['get'] ?? null,
                        put: $methods['put'] ?? null,
                        post: $methods['post'] ?? null,
                        delete: $methods['delete'] ?? null,
                        options: $methods['options'] ?? null,
                        head: $methods['head'] ?? null,
                        patch: $methods['patch'] ?? null,
                        trace: $methods['trace'] ?? null,
                        servers: $path->getServers(),
                        parameters: $path->getParameters(),
                    ),
                );
            }
        }

        return Documentation\OpenApiComponents::scope(
            $api
                ->withPaths($paths)->withInfo(new Info(ProductMetadata::name(), ProductMetadata::version()))
                ->withOpenapi('3.1.0'),
        );
    }
}
