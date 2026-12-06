<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Json\PayloadValidator;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class PayloadValidatorTest extends TestCase
{
    public function testValidatesRealApprovedDraft202012SchemaWithoutRewritingBytes(): void
    {
        $raw = '{ "schema":"urn:calendify:payload:content-event:1", "data":{"subtitle":"Invented"} }';
        self::assertSame($raw, $this->validator()->validate($raw, 'urn:calendify:payload:content-event:1'));
    }

    private function validator(): PayloadValidator
    {
        $document = file_get_contents(__DIR__ . '/../../../resources/schema/content-event-1.schema.json');
        self::assertIsString($document);

        return new PayloadValidator([$document]);
    }

    public function testRejectsShadowingAnAuthoritativeColumn(): void
    {
        $this->expectExceptionMessage('payload.invalid');
        $this
            ->validator()->validate(
                '{"schema":"urn:calendify:payload:content-event:1","data":{"publisher_id":"invented"}}',
                'urn:calendify:payload:content-event:1',
            );
    }

    public function testRejectsAnUninstalledVersion(): void
    {
        $this->expectExceptionMessage('payload.unsupported');
        $this
            ->validator()->validate(
                '{"schema":"urn:calendify:payload:content-event:99","data":{}}',
                'urn:calendify:payload:content-event:99',
            );
    }

    public function testRejectsValidPayloadForWrongField(): void
    {
        $this->expectExceptionMessage('payload.wrong_selector');
        $this
            ->validator()->validate(
                '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
                'urn:calendify:payload:content-event:1',
            );
    }

    public function testRejectsUndeclaredMetadataOwner(): void
    {
        $this->expectExceptionMessage('payload.unsupported_metadata');
        $this
            ->validator()->validate(
                '{"schema":"urn:calendify:payload:content-event:1","data":{"extensions":{"example.club":{"schema":"urn:example.club:1","data":{}}}}}',
                'urn:calendify:payload:content-event:1',
            );
    }

    public function testRepeatedSuccessDoesNotAdmitChangedOrDuplicateKeys(): void
    {
        $validator = $this->validator();
        $schema = 'urn:calendify:payload:content-event:1';
        foreach (range(1, 600) as $index) {
            $raw = '{"schema":"' . $schema . '","data":{"subtitle":"Invented ' . $index . '"}}';
            self::assertSame($raw, $validator->validate($raw, $schema));
        }
        $valid = '{"schema":"' . $schema . '","data":{"subtitle":"Invented"}}';
        foreach (range(1, 3) as $unused) {
            self::assertSame($valid, $validator->validate($valid, $schema));
        }
        $this->expectExceptionMessage('json.duplicate_key');
        $validator->validate(
            '{"schema":"' . $schema . '","data":{"subtitle":"Invented","subtitle":"Changed"}}',
            $schema,
        );
    }

    public function testAChangedCatalogueCannotReuseAnEarlierSuccessForTheSameUri(): void
    {
        $schema = 'urn:calendify:payload:content-event:1';
        $raw = '{"schema":"' . $schema . '","data":{}}';
        self::assertSame($raw, $this->validator()->validate($raw, $schema));
        $replacement = new PayloadValidator(
            ['{"$schema":"https://json-schema.org/draft/2020-12/schema","$id":"' . $schema . '","not":{}}'],
        );
        $this->expectExceptionMessage('payload.invalid');
        $replacement->validate($raw, $schema);
    }

    public function testOneInitialSelectorRetainsBytesAndRefusesRetiredVersions(): void
    {
        $type = new TypeDefinition(
            'example.payload',
            PublicationKind::Entry,
            'urn:example.payload:1',
            'event.create',
            'event.manage',
            'event.publish',
        );
        self::assertSame('urn:example.payload:1', $type->payloadSchema);
        $validator = $this->initialValidator();
        $raw = '{ "schema":"urn:example.payload:1", "data":{"subtitle":"Literal"} }';
        self::assertSame($raw, $validator->validate($raw, $type->payloadSchema));
        $this->expectExceptionMessage('payload.wrong_selector');
        $validator->validate('{"schema":"urn:example.payload:2","data":{}}', $type->payloadSchema);
    }

    private function initialValidator(): PayloadValidator
    {
        $document = file_get_contents(__DIR__ . '/../../../resources/schema/content-event-1.schema.json');
        self::assertIsString($document);
        $base = json_decode($document, true, flags: \JSON_THROW_ON_ERROR);
        $schemas = [];
        foreach (['urn:example.payload:1', 'urn:example.foreign:1'] as $selector) {
            $base['$id'] = $selector;
            $base['properties']['schema']['const'] = $selector;
            $schemas[] = json_encode($base, \JSON_THROW_ON_ERROR);
        }

        return new PayloadValidator($schemas);
    }

    public function testTypeCannotSelectAnotherInstalledSchema(): void
    {
        $validator = $this->initialValidator();
        $raw = '{"schema":"urn:example.foreign:1","data":{}}';
        self::assertSame($raw, $validator->validate($raw, 'urn:example.foreign:1'));
        $this->expectExceptionMessage('payload.wrong_selector');
        $validator->validate($raw, 'urn:example.payload:1');
    }

    public function testInitialSelectorRetainsStrictDuplicateDetectionAfterCachedSuccess(): void
    {
        $validator = $this->initialValidator();
        $raw = '{"schema":"urn:example.payload:1","data":{}}';
        self::assertSame($raw, $validator->validate($raw, 'urn:example.payload:1'));
        $this->expectExceptionMessage('json.duplicate_key');
        $validator->validate(
            '{"schema":"urn:example.payload:1","schema":"urn:example.foreign:1","data":{}}',
            'urn:example.payload:1',
        );
    }

    public function testTypeRequiresItsSingleInstalledSchemaDocument(): void
    {
        $provider = new class implements ContentTypeProvider {
            public function describe(): TypeDefinition
            {
                return new TypeDefinition(
                    'example.payload',
                    PublicationKind::Entry,
                    'urn:example.missing:1',
                    'event.create',
                    'event.manage',
                    'event.publish',
                );
            }

            public function schemas(): iterable
            {
                yield (string) file_get_contents(__DIR__ . '/../../../resources/schema/content-event-1.schema.json');
            }

            public function validate(PublicationDraft $draft, ValidationContext $context): array
            {
                return [];
            }
        };
        $this->expectExceptionMessage('type.payload_schema_missing');
        new TypeRegistry([$provider]);
    }

    public function testSingleSelectorRejectsNonUrnIdentifiers(): void
    {
        foreach (['', 'https://example.invalid/schema', 'relative-schema'] as $schema) {
            try {
                new TypeDefinition(
                    'example.payload',
                    PublicationKind::Entry,
                    $schema,
                    'event.create',
                    'event.manage',
                    'event.publish',
                );
                self::fail('Invalid descriptor must be refused.');
            } catch (DomainException $failure) {
                self::assertSame('type.incompatible_descriptor', $failure->getMessage());
            }
        }
    }

    public function testInitialBuiltinsRetainCurrentVirtualAndSessionMessageFields(): void
    {
        $registry = $this->builtinMetadataRegistry();
        foreach (
            [
                ['event', new stdClass()],
                [
                    'event',
                    [
                        'locationType' => 'physicalAndVirtual',
                        'virtualLocationName' => 'Invented room',
                        'virtualLocationUrl' => 'https://example.invalid/join',
                    ],
                ],
                ['session', ['track' => 'Engineering']],
                ['session', ['track' => 'Engineering', 'statusMessage' => '0']],
            ] as [$kind, $data]
        ) {
            $schema = 'urn:calendify:payload:content-' . $kind . ':1';
            self::assertSame($schema, $registry->definition('calendify.' . $kind)->payloadSchema);
            $raw = json_encode(['schema' => $schema, 'data' => $data], \JSON_THROW_ON_ERROR);
            $registry->validatePayload('calendify.' . $kind, $raw);
            self::assertTrue($registry->supportsPayloadSchema('calendify.' . $kind, $schema));
            self::assertFalse(
                $registry->supportsPayloadSchema('calendify.' . $kind, 'urn:calendify:payload:content-' . $kind . ':2'),
            );
        }
    }

    private function builtinMetadataRegistry(): TypeRegistry
    {
        return new TypeRegistry([new EventType(), new ScheduleType(), new SessionType()]);
    }

    public function testInitialSchemaRefusesUnknownModesAndOversizedMessages(): void
    {
        $registry = $this->builtinMetadataRegistry();
        foreach (
            [
                ['event', ['locationType' => 'invented']],
                ['session', ['statusMessage' => str_repeat('x', 2001)]],
            ] as [$kind, $data]
        ) {
            try {
                $registry->validatePayload(
                    'calendify.' . $kind,
                    json_encode(['schema' => 'urn:calendify:payload:content-' . $kind . ':1', 'data' => $data],
                        \JSON_THROW_ON_ERROR),
                );
                self::fail('Invalid mode or bounded metadata must refuse.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('payload.invalid', $failure->getMessage());
            }
        }
    }

    public function testVirtualParticipationLinkCannotUseAnExecutableUri(): void
    {
        $this->expectExceptionMessage('payload.invalid');
        $this->builtinMetadataRegistry()->validatePayload(
            'calendify.event',
            '{"schema":"urn:calendify:payload:content-event:1","data":{"locationType":"virtual","virtualLocationUrl":"javascript:alert(1)"}}',
        );
    }
}
