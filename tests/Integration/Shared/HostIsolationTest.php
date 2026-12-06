<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Tests\Fixtures\Shared\HostApi\HostItem;
use Calendify\Core\Tests\Fixtures\Shared\HostIsolationKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

#[Group('local-integration')]
final class HostIsolationTest extends TestCase
{
    /** @return iterable<string,array{bool}> */
    public static function apiModes(): iterable
    {
        yield 'Core HTTP enabled' => [true];
        yield 'Core HTTP disabled' => [false];
    }

    #[DataProvider('apiModes')]
    public function testUnrelatedResourcesAndRoutesKeepTheirHostPolicyWithoutOpeningCoreDatabase(bool $enabled): void
    {
        $root = sys_get_temp_dir() . '/calendify-host-isolation-' . bin2hex(random_bytes(8));
        mkdir($root, 0700, true);
        $kernel = new HostIsolationKernel($root, $enabled);
        try {
            $kernel->boot();
            $router = $kernel->getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            $routes = $router->getRouteCollection();
            self::assertSame('/api/v1/host-items/{id}', $routes->get('host_item')?->getPath());
            self::assertSame('/host-items/{id}', $routes->get('host_patch')?->getPath());
            self::assertSame('/host-identities/{id}', $routes->get('api_genid')?->getPath());
            self::assertSame('/host-documentation', $routes->get('api_doc')?->getPath());
            self::assertSame(
                $enabled ? '/api/v1/entries/{id}' : null,
                $routes
                    ->get('calendify_entry_read')?->getPath(),
            );
            foreach (['/api/v1/host-plain', '/api/v1/host-items/synthetic-host'] as $path) {
                $response = $kernel->handle(
                    Request::create($path, server: [
                        'HTTP_ACCEPT' => 'application/json',
                        'HTTP_AUTHORIZATION' => 'Bearer unrelated-host-value',
                    ]),
                );
                self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
                self::assertFalse($response->headers->has('X-Correlation-Id'));
                self::assertStringNotContainsString('no-store', $response->headers->get('Cache-Control') ?? '');
            }
            $response = $kernel->handle(Request::create('/api/v1/host-plain'));
            self::assertSame('preserved', $response->headers->get('X-Host'));
            self::assertStringContainsString('max-age=345', $response->headers->get('Cache-Control') ?? '');
            $metadata = $kernel->getContainer()->get('synthetic.metadata');
            self::assertInstanceOf(ResourceMetadataCollectionFactoryInterface::class, $metadata);
            $host = $metadata->create(HostItem::class)->getOperation('host_patch');
            self::assertInstanceOf(HttpOperation::class, $host);
            self::assertSame(['json' => ['application/merge-patch+json']], $host->getInputFormats());
            $factory = $kernel->getContainer()->get('synthetic.openapi');
            self::assertInstanceOf(OpenApiFactoryInterface::class, $factory);
            $api = $factory();
            self::assertSame('3.2.0', $api->getOpenapi());
            self::assertArrayHasKey(
                'id',
                ($api
                    ->getComponents()->getSchemas()['CollectionOccurrencePage'] ?? [])['properties'] ?? [],
            );
            $operation = $api->getPaths()->getPath('/api/v1/host-items/{id}')?->getGet();
            self::assertNotNull($operation);
            self::assertSame('Host summary', $operation->getSummary());
            self::assertSame('Host description', $operation->getDescription());
            self::assertNull($operation->getSecurity());
            self::assertNull($operation->getResponses()[503] ?? null);
            if ($enabled) {
                $coreDocument = $factory(['calendify_core' => true]);
                self::assertSame('3.1.0', $coreDocument->getOpenapi());
                self::assertNull($coreDocument->getPaths()->getPath('/api/v1/host-items/{id}'));
                self::assertNotNull($coreDocument->getPaths()->getPath('/api/v1/entries/{id}'));
            }
            if ($enabled) {
                $entry = $metadata->create(EntryResource::class)->getOperation('calendify_entry_update');
                self::assertInstanceOf(HttpOperation::class, $entry);
                self::assertSame(['json' => ['application/json'], 'xml' => ['application/xml', 'text/xml']],
                    $entry->getInputFormats());
                self::assertNotNull(
                    $api
                        ->getPaths()->getPath('/api/v1/entries/{id}')?->getGet()?->getResponses()[503] ?? null,
                );
            }
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($root);
        }
    }
}
