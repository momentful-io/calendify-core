<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\OpenApi;
use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Importing\Http\Resource\BulkImportInput;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Http\OpenApiFactory;
use Calendify\Core\Tests\Fixtures\Shared\CoreOpenApi;
use Closure;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PublishedFieldBoundsTest extends TestCase
{
    public function testPublishedImportBoundsMatchTheOwningContractsAndRejectTheFirstExcessValue(): void
    {
        $parameter = (new ReflectionClass(BulkImportInput::class))->getConstructor()?->getParameters()[1];
        self::assertNotNull($parameter);
        $schema = $parameter->getAttributes(ApiProperty::class)[0]->newInstance()->getOpenapiContext();
        self::assertNotNull($schema);
        $graph = $schema['items']['properties']['graphs']['items']['properties'];
        $key = $graph['aliases']['items']['properties'];
        self::assertSame('^' . ExternalKey::ENTITY_PATTERN . '$', $key['entity']['pattern']);
        self::assertSame(ExternalKey::MAX_SCOPE_PARTS, $key['scope']['maxItems']);
        self::assertSame(ExternalKey::MAX_SCOPE_PART_LENGTH, $key['scope']['items']['maxLength']);
        self::assertSame(ImportPublication::MAX_FEED_UID_LENGTH, $graph['feedUid']['maxLength']);
        self::assertSame(ImportGraph::MAX_PARENTS, $graph['parents']['maxItems']);
        self::assertSame(ImportGraph::MAX_ALIASES, $graph['aliases']['maxItems']);
        self::assertSame(ImportGraph::MAX_MEDIA, $graph['media']['maxItems']);
        $maximum = $key['externalId']['maxLength'];
        self::assertSame(ExternalKey::MAX_IDENTIFIER_LENGTH, $maximum);
        self::assertSame($maximum, mb_strlen((new ExternalKey('note', str_repeat('ü', $maximum)))->externalId));
        $this->refused(static fn() => new ExternalKey('note', str_repeat('ü', $maximum + 1)),
            'import.invalid_identity',
        );
        $media = $graph['media']['items']['properties'];
        $maximum = $media['caption']['maxLength'];
        self::assertSame(MediaText::MAX_CAPTION_LENGTH, $maximum);
        self::assertSame($maximum, mb_strlen((new MediaText('en', caption: str_repeat('ü', $maximum)))->caption ?? ''));
        $this->refused(static fn() => new MediaText('en', caption: str_repeat('ü', $maximum + 1)),
            'media.invalid_text',
        );
        self::assertSame(MediaText::MAX_ALT_LENGTH, $media['alt']['maxLength']);
    }

    private function refused(Closure $work, string $detail): void
    {
        try {
            $work();
            self::fail('The first value outside the published contract must refuse.');
        } catch (Failure $failure) {
            self::assertSame($detail, $failure->detailCode());
        }
    }

    public function testCatalogueDocumentUsesTheSameClosedChoicesAndRandomSeedBoundary(): void
    {
        $paths = new Paths();
        $paths->addPath(
            '/api/v1/entries',
            new PathItem(get: CoreOpenApi::operation(EntryResource::class, '/entries', 'GET')),
        );
        $inner = $this->createStub(OpenApiFactoryInterface::class);
        $inner->method('__invoke')->willReturn(new OpenApi(new Info('Catalogue', '1'), [], $paths));
        $api = (new OpenApiFactory($inner, '/api/v1'))();
        $parameters = [];
        foreach ($api->getPaths()->getPath('/api/v1/entries')?->getGet()?->getParameters() ?? [] as $parameter) {
            $parameters[$parameter->getName()] = $parameter->getSchema();
        }
        self::assertSame(CatalogueQuery::PERSONAL_SCOPES, $parameters['personal']['enum']);
        self::assertSame(CatalogueQuery::SORTS, $parameters['sort']['enum']);
        foreach ([CatalogueQuery::SEED_MIN_LENGTH, CatalogueQuery::SEED_MAX_LENGTH] as $length) {
            self::assertSame(
                str_repeat('a', $length),
                (new CatalogueQuery(sort: 'random', seed: str_repeat('a', $length)))->seed,
            );
            self::assertSame(1, preg_match('~' . $parameters['seed']['pattern'] . '~D', str_repeat('a', $length)));
        }
        foreach ([CatalogueQuery::SEED_MIN_LENGTH - 1, CatalogueQuery::SEED_MAX_LENGTH + 1] as $length) {
            $this->refused(static fn() => new CatalogueQuery(sort: 'random', seed: str_repeat('a', $length)),
                'catalogue.invalid_random_seed');
            self::assertSame(0, preg_match('~' . $parameters['seed']['pattern'] . '~D', str_repeat('a', $length)));
        }
    }
}
