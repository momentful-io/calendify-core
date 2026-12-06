<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Publication\PublishingState;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Core\Extension\Builtin\Type;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Shared\Json\PayloadValidator;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use stdClass;

final class PublicationDraftDescriptorTest extends TestCase
{
    public function testBuiltinDescriptorsSelectTheirRealSchemasAndEncodeEmptyObjects(): void
    {
        foreach (
            [
                new Type\CalendarType(),
                new Type\EventType(),
                new Type\ScheduleType(),
                new Type\SessionType(),
                new Type\ProgrammeType(),
                new Type\EntryType(),
            ] as $provider
        ) {
            $type = $provider->describe();
            $draft = PublicationDraft::forType(
                type: $type,
                publisher: Identity::create(),
                locale: 'en',
                title: 'Invented',
                slug: 'invented',
            );
            (new PayloadValidator($provider->schemas()))->validate($draft->payload, $type->payloadSchema);
            self::assertSame($type->key, $draft->type);
            self::assertSame($type->payloadSchema, json_decode($draft->payload, flags: \JSON_THROW_ON_ERROR)->schema);
            self::assertInstanceOf(stdClass::class, json_decode($draft->payload, flags: \JSON_THROW_ON_ERROR)->data);
            self::assertSame('private', $draft->visibility);
            self::assertSame('draft', $draft->state);
        }
    }

    public function testCustomDescriptorsAndExplicitPublishingChoicesRemainAvailable(): void
    {
        $type = new TypeDefinition(
            'example.custom',
            PublicationKind::Entry,
            'urn:example:custom:4',
            'custom.create',
            'custom.manage',
            'custom.publish',
        );
        $draft = PublicationDraft::forType(
            type: $type,
            publisher: Identity::create(),
            locale: 'en',
            title: 'Invented',
            slug: 'invented',
            data: ['note' => "Text \" / 日\n"],
            visibility: 'registered',
            state: 'published',
        );
        $payload = json_decode($draft->payload, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($type->payloadSchema, $payload->schema);
        self::assertSame("Text \" / 日\n", $payload->data->note);
        self::assertSame('registered', $draft->visibility);
        self::assertSame('published', $draft->state);
        self::assertSame(
            $draft->payload,
            (new PublicationDraft(
                $draft->publisher, $type->key, 'en', 'Invented', 'invented', $draft->payload,
            ))->payload,
        );
    }

    public function testAProviderSelectsTheSameDraftAsItsDescriptor(): void
    {
        $publisher = Identity::create();
        $fromProvider = PublicationDraft::forType(new Type\EventType(), $publisher, 'en', 'Gathering', 'gathering');
        $fromDescriptor = PublicationDraft::forType((new Type\EventType())->describe(), $publisher, 'en', 'Gathering', 'gathering');
        self::assertEquals($fromDescriptor, $fromProvider);
        self::assertSame(Type\EventType::KEY, $fromProvider->type);
    }

    public function testVisibilityAndStateAcceptTheirEnumsOrTheirValues(): void
    {
        $publisher = Identity::create();
        $fromEnums = PublicationDraft::forType(
            new Type\EventType(), $publisher, 'en', 'Gathering', 'gathering',
            visibility: Visibility::Public, state: PublishingState::Published,
        );
        $fromValues = PublicationDraft::forType(
            new Type\EventType(), $publisher, 'en', 'Gathering', 'gathering',
            visibility: 'public', state: 'published',
        );
        self::assertEquals($fromValues, $fromEnums);
        self::assertSame(['public', 'published'], [$fromEnums->visibility, $fromEnums->state]);
        $direct = new PublicationDraft(
            $publisher, Type\EventType::KEY, 'en', 'Gathering', 'gathering', $fromEnums->payload,
            Visibility::Registered, PublishingState::Archived,
        );
        self::assertSame(['registered', 'archived'], [$direct->visibility, $direct->state]);
        foreach ([['everyone', 'draft'], ['public', 'live']] as [$visibility, $state]) {
            try {
                PublicationDraft::forType(
                    new Type\EventType(), $publisher, 'en', 'Gathering', 'gathering',
                    visibility: $visibility, state: $state,
                );
                self::fail('An unknown value must be refused.');
            } catch (Failure $failure) {
                self::assertSame(FailureKind::InvalidInput, $failure->kind());
                self::assertSame('publication.invalid_state', $failure->detailCode());
            }
        }
    }

    public function testUnencodableTypeDataUsesTheNormalCoreInputFailure(): void
    {
        foreach ([['text' => "\xB1"], ['number' => \INF]] as $data) {
            try {
                PublicationDraft::forType(
                    type: (new Type\EventType())->describe(),
                    publisher: Identity::create(),
                    locale: 'en',
                    title: 'Invented',
                    slug: 'invented',
                    data: $data,
                );
                self::fail('Unencodable data must be refused.');
            } catch (Failure $failure) {
                self::assertSame(FailureKind::InvalidInput, $failure->kind());
                self::assertSame('request.invalid', $failure->publicCode());
                self::assertSame('json.invalid', $failure->detailCode());
            }
        }
        $parameter = (new ReflectionMethod(PublicationDraft::class, 'forType'))->getParameters()[5];
        self::assertSame('data', $parameter->getName());
        self::assertCount(1, $parameter->getAttributes(SensitiveParameter::class));
    }
}
