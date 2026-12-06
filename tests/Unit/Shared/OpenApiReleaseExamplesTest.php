<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;
use Calendify\Core\Module\Publishing\Http\Resource\CreatePublicationInput;
use Calendify\Core\Module\Publishing\Http\Resource\TimeInput;
use Calendify\Core\Shared\Http\Documentation\WorkflowExamples;
use Calendify\Core\Shared\Http\OpenApiFactory;
use Calendify\Core\Shared\ProductMetadata;
use PHPUnit\Framework\TestCase;

final class OpenApiReleaseExamplesTest extends TestCase
{
    public function testCoreDocumentVersionDoesNotChangeTheHostDocumentVersion(): void
    {
        $inner = $this->createStub(OpenApiFactoryInterface::class);
        $inner->method('__invoke')->willReturn(new OpenApi(new Info('Host', 'host-version'), [], new Paths()));
        $factory = new OpenApiFactory($inner, '/api/v1');
        self::assertSame('host-version', $factory()->getInfo()->getVersion());
        self::assertSame(ProductMetadata::version(), $factory(['calendify_core' => true])->getInfo()->getVersion());
    }

    public function testGeneratedCreationExamplesPassTheActualTransportConversion(): void
    {
        foreach (['entries' => 'content', 'collections' => 'collection'] as $family => $kind) {
            $operation = new Operation(
                requestBody: new RequestBody(
                    content: new ArrayObject(
                        ['application/json' => new MediaType()],
                    ),
                ),
            );
            $operation = WorkflowExamples::apply($operation, 'entries' === $family ? 'entry_creation' : 'collection_creation');
            $content = $operation->getRequestBody()?->getContent();
            self::assertNotNull($content);
            $example = $content['application/json']->getExample();
            self::assertIsArray($example);
            $payload = json_encode($example['payload'], \JSON_THROW_ON_ERROR);
            if (isset($example['time'])) {
                self::assertIsArray($example['time']);
                $example['time'] = new TimeInput(...$example['time']);
            }
            $draft = (new CreatePublicationInput(...$example))->draft($payload);
            self::assertSame('public', $draft->visibility);
            self::assertSame('published', $draft->state);
            self::assertStringContainsString('urn:calendify:payload:' . $kind . '-', $draft->payload);
            self::assertSame('entries' === $family, null !== $draft->time);
        }
    }
}
