<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\OpenApi;
use Calendify\Core\Api\Publishing\Dto\PublicationEditingContext;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Http\Resource\SeriesOccurrencesResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationEditingResource;
use Calendify\Core\Shared\Http\OpenApiFactory;
use Calendify\Core\Tests\Fixtures\Shared\CoreOpenApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class EditorialHttpBoundaryTest extends TestCase
{
    public function testBlindManagementContextSerializesWithoutPrivatePreviewOrType(): void
    {
        $view = new PublicationEditingContext(Identity::create(), '7', null, null, null, null, null, null, false);
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);
        $wire = json_decode(
            $serializer->serialize(PublicationEditingResource::from($view), 'json', ['skip_null_values' => false]),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertSame((string) $view->id, $wire['id']);
        self::assertSame('7', $wire['version']);
        foreach (['title', 'titleLocale', 'type', 'kind', 'visibility', 'state', 'preview'] as $field) {
            self::assertArrayHasKey($field, $wire);
            self::assertNull($wire[$field]);
        }
        self::assertFalse($wire['canPublish']);
    }

    public function testAuthoringDocumentationRequiresBearerWhileDirectPublicDatesAllowAnonymous(): void
    {
        $editorialUri = '/editorial/publications/{id}';
        $seriesUri = '/entries/{id}/series/{series}/occurrences';
        $paths = new Paths();
        $paths->addPath('/api/v1' . $editorialUri, new PathItem(
            get: CoreOpenApi::operation(PublicationEditingResource::class, $editorialUri, 'GET'),
        ));
        $paths->addPath('/api/v1' . $seriesUri, new PathItem(
            get: CoreOpenApi::operation(SeriesOccurrencesResource::class, $seriesUri, 'GET'),
        ));
        $paths->addPath('/api/v1/host-resource', new PathItem(get: new Operation(description: 'Host policy')));
        $inner = $this->createStub(OpenApiFactoryInterface::class);
        $inner->method('__invoke')->willReturn(new OpenApi(new Info('Editorial', '1'), [], $paths));
        $api = (new OpenApiFactory($inner, '/api/v1'))();
        $editorial = $api->getPaths()->getPath('/api/v1' . $editorialUri)?->getGet();
        self::assertNotNull($editorial);
        self::assertSame([['coreBearer' => []]], $editorial->getSecurity());
        $parameters = [];
        foreach ($editorial->getParameters() ?? [] as $parameter) {
            $parameters[] = $parameter->getName();
        }
        self::assertEqualsCanonicalizing(['locale', 'field'], $parameters);
        $series = $api->getPaths()->getPath('/api/v1' . $seriesUri)?->getGet();
        self::assertNotNull($series);
        self::assertCount(2, $series->getSecurity() ?? []);
        $host = $api->getPaths()->getPath('/api/v1/host-resource')?->getGet();
        self::assertNotNull($host);
        self::assertSame('Host policy', $host->getDescription());
        self::assertNull($host->getSecurity());
    }
}
