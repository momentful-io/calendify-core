<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Components;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\Model\Schema;
use ApiPlatform\OpenApi\Model\SecurityScheme;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Http\Resource\PersonalStreamResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryResource;
use Calendify\Core\Module\Publishing\Http\Resource\LocationResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Calendify\Core\Shared\Http\Documentation\OpenApiComponents;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\OpenApiFactory;
use Calendify\Core\Tests\Fixtures\Shared\CoreOpenApi;
use PHPUnit\Framework\TestCase;

final class OpenApiOwnershipTest extends TestCase
{
    public function testReachableEncodedComponentCycleTerminatesWithoutInheritingHostSecurity(): void
    {
        $schema = new Schema();
        $schema['allOf'] = [['$ref' => '#/components/schemas/Loop~1schema']];
        $paths = new Paths();
        $paths->addPath('/owned', new PathItem(get: new Operation(responses: [
            200 => new Response(
                content: new ArrayObject(
                    ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Loop~1schema']]],
                ),
            ),
        ])));
        $source = (new OpenApi(new Info('Host', '1'), [], $paths, new Components(
            schemas: new ArrayObject(['Loop/schema' => $schema, 'Unused' => new Schema()]),
            securitySchemes: new ArrayObject(['HostOnly' => new SecurityScheme(type: 'http', scheme: 'bearer')]),
        )))
            ->withSecurity([['HostOnly' => []]]);
        $scoped = OpenApiComponents::scope($source);
        $schemas = $scoped->getComponents()->getSchemas();
        self::assertNotNull($schemas);
        self::assertCount(1, $schemas);
        self::assertSame($schema, $schemas['Loop/schema']);
        self::assertSame([], $scoped->getSecurity());
        self::assertSame([['HostOnly' => []]], $source->getSecurity());
    }

    public function testObjectSecurityRequirementsUseTheSameCollisionMappingWithoutMutatingTheirSource(): void
    {
        $requirement = new ArrayObject(['coreBearer' => []]);
        $operation = new Operation(security: [$requirement]);
        $updated = OpenApiComponents::operation($operation, [], ['coreBearer' => 'coreBearerCore1']);
        $security = $updated->getSecurity();
        self::assertNotNull($security);
        self::assertInstanceOf(ArrayObject::class, $security[0]);
        self::assertSame(['coreBearerCore1' => []], $security[0]->getArrayCopy());
        self::assertSame(['coreBearer' => []], $requirement->getArrayCopy());
    }

    public function testCollidingHostComponentsRemainIntactAndCoreUsesItsOwnReachableClosure(): void
    {
        $hostSchema = new Schema();
        $hostSchema['type'] = 'object';
        $hostSchema['properties'] = ['hostOnly' => ['type' => 'integer']];
        $hostBearer = new SecurityScheme(type: 'apiKey', name: 'X-Host-Token', in: 'header');
        $paths = new Paths();
        $paths->addPath('/api/v1/host', new PathItem(get: new Operation(security: [['coreBearer' => []]])));
        $paths->addPath(
            '/api/v1/account/stream',
            new PathItem(get: CoreOpenApi::operation(PersonalStreamResource::class, '/account/stream', 'GET')),
        );
        $source = new OpenApi(new Info('Host', '1'), [], $paths, new Components(
            schemas: new ArrayObject(
                [
                    'CalendifyPersonalStreamPage' => $hostSchema,
                    'CalendifyPersonalStreamPageCore1' => $hostSchema,
                    'HostOnly' => $hostSchema,
                ],
            ),
            securitySchemes: new ArrayObject(
                ['coreBearer' => $hostBearer, 'coreFeed' => $hostBearer, 'HostOnly' => $hostBearer],
            ),
        ));
        $inner = $this->createStub(OpenApiFactoryInterface::class);
        $inner->method('__invoke')->willReturn($source);
        $factory = new OpenApiFactory($inner, '/api/v1');
        $combined = $factory();
        $combinedSchemas = $combined->getComponents()->getSchemas();
        self::assertNotNull($combinedSchemas);
        $combinedSecurity = $combined->getComponents()->getSecuritySchemes();
        self::assertNotNull($combinedSecurity);
        $sourceSchemas = $source->getComponents()->getSchemas();
        self::assertNotNull($sourceSchemas);
        $sourceSecurity = $source->getComponents()->getSecuritySchemes();
        self::assertNotNull($sourceSecurity);
        self::assertSame($hostSchema, $combinedSchemas['CalendifyPersonalStreamPage']);
        self::assertSame($hostBearer, $combinedSecurity['coreBearer']);
        self::assertSame([['coreBearer' => []]],
            $combined
                ->getPaths()->getPath('/api/v1/host')?->getGet()?->getSecurity());
        $core = $factory(['calendify_core' => true]);
        $coreSchemas = $core->getComponents()->getSchemas();
        self::assertNotNull($coreSchemas);
        $coreSecurity = $core->getComponents()->getSecuritySchemes();
        self::assertNotNull($coreSecurity);
        self::assertNull($core->getPaths()->getPath('/api/v1/host'));
        self::assertFalse($coreSchemas->offsetExists('HostOnly'));
        self::assertFalse($coreSchemas->offsetExists('CalendifyPersonalStreamPage'));
        self::assertFalse($coreSecurity->offsetExists('coreBearer'));
        self::assertFalse($coreSecurity->offsetExists('coreFeedCore1'));
        $operation = $core->getPaths()->getPath('/api/v1/account/stream')?->getGet();
        self::assertNotNull($operation);
        self::assertSame([['coreBearerCore1' => []]], $operation->getSecurity());
        $response = $operation->getResponses()[200] ?? null;
        self::assertNotNull($response);
        self::assertSame(
            '#/components/schemas/CalendifyPersonalStreamPageCore2',
            $response->getContent()['application/json']['schema']['$ref'],
        );
        self::assertTrue($coreSchemas->offsetExists('CalendifyPersonalStreamPageCore2'));
        self::assertSame($hostSchema, $sourceSchemas['CalendifyPersonalStreamPage']);
        self::assertCount(3, $sourceSchemas);
        self::assertCount(3, $sourceSecurity);
        self::assertSame('3.2.0', $combined->getOpenapi());
        self::assertSame('3.1.0', $core->getOpenapi());
    }

    public function testEveryCatalogueExamplePassesTheActualAggregatePreconditionGrammar(): void
    {
        foreach (
            [
                'category' => ['categories', CategoryResource::class],
                'person' => ['people', PersonResource::class],
                'location' => ['locations', LocationResource::class],
            ] as $kind => [$plural, $resource]
        ) {
            $uri = '/api/v1/' . $plural . '/{id}';
            $paths = new Paths();
            $paths->addPath($uri, new PathItem(
                patch: CoreOpenApi::operation($resource, '/' . $plural . '/{id}', 'PATCH'),
                delete: CoreOpenApi::operation($resource, '/' . $plural . '/{id}', 'DELETE'),
            ));
            $inner = $this->createStub(OpenApiFactoryInterface::class);
            $inner->method('__invoke')->willReturn(new OpenApi(new Info('Catalogue', '1'), [], $paths));
            $api = (new OpenApiFactory($inner, '/api/v1'))();
            foreach (
                [
                    $api
                        ->getPaths()->getPath($uri)?->getPatch(),
                    $api
                        ->getPaths()->getPath($uri)?->getDelete(),
                ] as $operation
            ) {
                self::assertNotNull($operation);
                $parameters = array_values(
                    array_filter($operation->getParameters() ?? [], static fn($p): bool => 'If-Match' === $p->getName()),
                );
                self::assertCount(1, $parameters);
                self::assertSame(
                    '1',
                    EntityTags::expectedVersion(
                        $parameters[0]->getExample(),
                        $kind,
                        Identity::fromString('00000000-0000-4000-8000-000000000001'),
                    ),
                );
            }
        }
    }
}
