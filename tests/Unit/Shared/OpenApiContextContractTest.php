<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use Calendify\Core\Api\Publishing\Dto\PublicationContext;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\AccountProfileResource;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Module\Publishing\Http\Resource\MainCollectionChoicesResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationContextResource;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\OpenApiFactory;
use Calendify\Core\Tests\Fixtures\Shared\CoreOpenApi;
use LogicException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

final class OpenApiContextContractTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function families(): iterable
    {
        yield 'entries' => ['entries'];
        yield 'collections' => ['collections'];
    }

    public function testDeclaredMainCollectionChoicesRequiresBearerInThePublishedContract(): void
    {
        $resource = new ReflectionClass(MainCollectionChoicesResource::class);
        $metadata = $resource->getAttributes(ApiResource::class)[0]->newInstance();
        self::assertCount(1, $metadata->getOperations() ?? []);
        foreach ($metadata->getOperations() ?? [] as $operation) {
            $uri = '/api/v1' . $operation->getUriTemplate();
            $paths = new Paths();
            $paths->addPath($uri, new PathItem(get: CoreOpenApi::operation(
                MainCollectionChoicesResource::class,
                (string) $operation->getUriTemplate(),
                'GET',
            )));
            $inner = $this->createStub(OpenApiFactoryInterface::class);
            $inner->method('__invoke')->willReturn(new OpenApi(new Info('Main choices contract', '0.1'), [], $paths));
            $api = (new OpenApiFactory($inner, '/api/v1'))();
            self::assertSame([['coreBearer' => []]], $api->getPaths()->getPath($uri)?->getGet()?->getSecurity());
        }
    }

    public function testAccountWriteExampleIsAcceptedByTheActualAccountPreconditionParser(): void
    {
        $paths = new Paths();
        $paths->addPath(
            '/api/v1/accounts/{id}',
            new PathItem(patch: CoreOpenApi::operation(AccountProfileResource::class, '/accounts/{id}', 'PATCH')),
        );
        $inner = $this->createStub(OpenApiFactoryInterface::class);
        $inner->method('__invoke')->willReturn(new OpenApi(new Info('Account contract', '0.1'), [], $paths));
        $api = (new OpenApiFactory($inner, '/api/v1'))();
        $patch = $api->getPaths()->getPath('/api/v1/accounts/{id}')?->getPatch();
        self::assertNotNull($patch);
        $conditions = array_values(
            array_filter(
                $patch->getParameters() ?? [],
                static fn($parameter): bool => 'If-Match' === $parameter->getName(),
            ),
        );
        self::assertCount(1, $conditions);
        $example = $conditions[0]->getExample();
        self::assertIsString($example);
        self::assertSame(
            '1',
            EntityTags::expectedVersion(
                $example,
                'account',
                Identity::fromString('00000000-0000-4000-8000-000000000001'),
            ),
        );
    }

    #[DataProvider('families')]
    public function testPublishedContextSchemaAcceptsActualMainLinksAndProtectsItsClosedShape(string $family): void
    {
        $schema = $this->schema($family);
        $validator = new Validator();
        foreach (
            [
                null,
                new PublicationLink(Identity::create(), PublicationKind::Collection, 'calendify.calendar', 'Readable Main', 'en'),
            ] as $main
        ) {
            $resource = PublicationContextResource::from(
                new PublicationContext(Identity::create(), null, [], [], null, 'en', mainCollection: $main),
            );
            $document = json_decode(json_encode($resource, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $document);
            self::assertTrue($validator->validate($document, $schema)->isValid());
        }
        self::assertInstanceOf(stdClass::class, $document->mainCollection);
        $document->mainCollection->kind = 'content';
        self::assertFalse($validator->validate($document, $schema)->isValid());
        $document->mainCollection->kind = 'collection';
        $document->mainCollection->privateOwner = (string) Identity::create();
        self::assertFalse($validator->validate($document, $schema)->isValid());
        unset($document->mainCollection);
        self::assertFalse($validator->validate($document, $schema)->isValid());
    }

    private function schema(string $family): object
    {
        $uri = '/api/v1/' . $family . '/{id}/context';
        $paths = new Paths();
        $resource = 'entries' === $family ? EntryResource::class : CollectionResource::class;
        $paths->addPath($uri, new PathItem(get: CoreOpenApi::operation($resource, '/' . $family . '/{id}/context', 'GET')));
        $inner = $this->createStub(OpenApiFactoryInterface::class);
        $inner->method('__invoke')->willReturn(new OpenApi(new Info('Context contract', '0.1'), [], $paths));
        $api = (new OpenApiFactory($inner, '/api/v1'))();
        $path = $api->getPaths()->getPath($uri);
        self::assertNotNull($path);
        $get = $path->getGet();
        self::assertNotNull($get);
        $responses = $get->getResponses();
        self::assertNotNull($responses);
        $response = $responses[200] ?? null;
        self::assertInstanceOf(Response::class, $response);
        $content = $response->getContent();
        self::assertInstanceOf(ArrayObject::class, $content);
        $json = $content['application/json'];
        self::assertIsArray($json);
        $shape = $json['schema'] ?? throw new LogicException('Missing context schema.');
        $schema = json_decode(json_encode($shape, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
        self::assertIsObject($schema);

        return $schema;
    }
}
