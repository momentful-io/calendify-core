<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Importing;

use Calendify\Core\Api\Operations\Importing\Configuration\ImportLimits;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\ContentImporter;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportBatch;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportMediaPlacement;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Extension\Contract\Import\SourceScope;
use Calendify\Core\Module\Importing\ImporterRegistry;
use Calendify\Core\Module\Importing\ImportPreparation;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportProtocolTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function invalidDetails(): iterable
    {
        yield 'moderation state' => ['held', null];
        yield 'publication state' => ['archived', null];
        yield 'unknown event state' => ['complete', null];
        yield 'empty language' => ['scheduled', ''];
        yield 'free form language' => ['scheduled', 'German and English'];
    }

    public function testParsedDocumentsKeepExactBytesAndSourceBoundNormalizationWithoutAnInstalledParser(): void
    {
        $publisher = Identity::create();
        $scope = new SourceScope(Identity::create(), $publisher, 'normalized', 'example.external');
        $graph = new ImportGraph(
            new ImportPublication(
                'event', 'one',
                new PublicationDraft(
                    $publisher,
                    'example.untimed',
                    'en',
                    'Normalized',
                    'normalized',
                    '{"schema":"urn:example:untimed:1","data":{}}',
                ),
            ),
        );
        $batch = new ImportBatch([$graph], true, null);
        $preparation = new ImportPreparation(new ImporterRegistry([]));
        $validated = [];
        $validate = static function ($candidate) use (&$validated): void {
            $validated[] = $candidate;
        };
        $first = $preparation->prepare(new BoundedDocument('{}', batch: $batch), $scope, $validate);
        $second = $preparation->prepare(new BoundedDocument('{ }', batch: $batch), $scope, $validate);
        self::assertSame([$graph, $graph], $validated);
        self::assertSame(hash('sha256', '{}', true), $first->manifestHash);
        self::assertNotSame($first->manifestHash, $second->manifestHash);
        self::assertSame($first->normalizationHash, $second->normalizationHash);
        $other = new SourceScope(Identity::create(), $publisher, 'normalized', 'example.external');
        self::assertNotSame(
            $first->normalizationHash,
            $preparation->prepare(new BoundedDocument('{}', batch: $batch), $other, $validate)->normalizationHash,
        );
    }

    public function testParsedDocumentsRespectAnImmutableDeclaredInputLimit(): void
    {
        $limits = new ImportLimits(1);
        $publisher = Identity::create();
        $graph = new ImportGraph(
            new ImportPublication(
                'event', 'one',
                new PublicationDraft(
                    $publisher,
                    'example.untimed',
                    'en',
                    'Normalized',
                    'normalized',
                    '{"schema":"urn:example:untimed:1","data":{}}',
                ),
            ), aliases: [new ExternalKey('event', 'alias')],
        );
        $document = new BoundedDocument('{}', batch: new ImportBatch([$graph], true, null), limits: $limits);
        $preparation = new ImportPreparation(new ImporterRegistry([]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('import.document_too_many_rows');
        $preparation->prepare(
            $document,
            new SourceScope(Identity::create(), $publisher, 'normalized', 'example.external'),
            static function (): void {},
        );
    }

    public function testExplicitDocumentBoundDoesNotRaiseTheDefaultAcquisitionLimit(): void
    {
        $bytes = str_repeat('x', 1048577);
        self::assertSame($bytes, (new BoundedDocument($bytes, 16777216))->content);
        $this->expectException(InvalidArgumentException::class);
        new BoundedDocument($bytes);
    }

    public function testRelativeClockIsPartOfTheImportSourceHashEvenWhenSqlColumnsMatch(): void
    {
        $publisher = Identity::create();
        $first = RelativeTimeDefinition::zoned(0, '09:00:00', 3600);
        $second = RelativeTimeDefinition::zoned(0, '10:00:00', 3600);
        self::assertSame($first->columns(), $second->columns());
        $input = static fn(RelativeTimeDefinition $time): ImportPublication => new ImportPublication(
            'entry', '500', new PublicationDraft(
                $publisher,
                'calendify.entry',
                'en',
                'Same entry',
                'same-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                time: $time,
            ),
        );
        self::assertNotSame($input($first)->sourceHash(), $input($second)->sourceHash());
    }

    public function testPreviouslyStoredDefaultHashRemainsCompatibleAndNonDefaultDetailsHaveAGoldenHash(): void
    {
        $source = Identity::fromString('11111111-1111-4111-8111-111111111111');
        $draft = static fn(?ContentDetails $details): PublicationDraft => new PublicationDraft(
            $source,
            'example.untimed',
            'en',
            'Fixture title',
            'fixture-slug',
            '{"schema":"urn:example:untimed:1","data":{}}',
            details: $details,
        );
        // Independently calculated with Python's json/hashlib, not this PHP encoder.
        $old = 'd1d4d8b19ceaea46d84bce1b862cfff25a4d335f67f9d3371018634124e8d8e6';
        self::assertSame(
            $old,
            bin2hex((new ImportPublication('event', '500', $draft(null), 'fixture-feed'))->sourceHash()),
        );
        self::assertSame(
            $old,
            bin2hex((new ImportPublication('event', '500', $draft(new ContentDetails()), 'fixture-feed'))->sourceHash()),
        );
        self::assertSame(
            '6e4a4ef5d6174ec90d762384a0d3188ebf64ce744e3c0959c822bcbd79110709',
            bin2hex(
                (new ImportPublication(
                    'event', '500', $draft(new ContentDetails('cancelled', 'de')), 'fixture-feed',
                ))->sourceHash(),
            ),
        );
    }

    public function testFullScopedKeyHashAndIdentityAreOrderedAndSupportTheDeclaredMaximumScope(): void
    {
        $source = Identity::fromString('11111111-1111-4111-8111-111111111111');
        $key = new ExternalKey('event.foreign', 'shared', ['event_list', '100']);
        self::assertSame(
            '749a66ae7004f0aec0ed7eb31946fce0f80112356a8e7d1b2194c6240d71dd6c',
            bin2hex($key->hash($source)),
        );
        self::assertNotSame(
            $key->hash($source),
            (new ExternalKey('event.foreign', 'shared', ['100', 'event_list']))->hash($source),
        );
        self::assertNotSame(
            (string) $key->initialTarget($source),
            (string) (new ExternalKey('event.foreign', 'shared'))->initialTarget($source),
        );
        $large = new ExternalKey('event.foreign', str_repeat('😀', 512), array_fill(0, 16, str_repeat('é', 255)));
        self::assertSame(36, \strlen((string) $large->initialTarget($source)));
    }

    public function testMediaHashIsOrderedAndIgnoresOnlyTheCurrentOriginalVersionGuard(): void
    {
        $source = Identity::fromString('11111111-1111-4111-8111-111111111111');
        $item = new ImportPublication(
            'event',
            '500',
            new PublicationDraft(
                $source,
                'example.untimed',
                'en',
                'Fixture title',
                'fixture-slug',
                '{"schema":"urn:example:untimed:1","data":{}}',
            ),
            'fixture-feed',
        );
        $graph = static fn(array $media): ImportGraph => new ImportGraph($item, media: $media);
        $use = static fn(
            string $version,
            string $alt = 'Source alt',
            string $locale = 'en',
        ): ImportMediaPlacement => new ImportMediaPlacement('cover', $locale, $source, $version, $alt);
        self::assertSame(
            '000f68263cb6ff11129e841426dcbf49048c6771173f395a4fc2524bb7a27a9a',
            bin2hex($graph([])->sourceHash($source)),
        );
        self::assertNotSame($graph([])->sourceHash($source), $graph([$use('1')])->sourceHash($source));
        self::assertSame($graph([$use('1')])->sourceHash($source), $graph([$use('2')])->sourceHash($source));
        self::assertNotSame(
            $graph([$use('1')])->sourceHash($source),
            $graph([$use('1', 'Corrected alt')])->sourceHash($source),
        );
        $remove = new ImportMediaPlacement('gallery.1', 'en');
        self::assertSame(
            $graph([$use('1'), $remove])->sourceHash($source),
            $graph([$remove, $use('1')])->sourceHash($source),
        );
        self::assertSame(
            $graph([$use('1', locale: 'de-DE')])->sourceHash($source),
            $graph([$use('1', locale: 'de-de')])->sourceHash($source),
        );
    }

    public function testSourceMediaCannotHaveAmbiguousSlotLocales(): void
    {
        $source = Identity::create();
        $item = new ImportPublication(
            'event',
            '500',
            new PublicationDraft(
                $source,
                'example.untimed',
                'en',
                'Fixture title',
                'fixture-slug',
                '{"schema":"urn:example:untimed:1","data":{}}',
            ),
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('import.duplicate_media_slot');
        new ImportGraph($item, media: [
            new ImportMediaPlacement('cover', 'de-DE'),
            new ImportMediaPlacement('cover', 'de-de'),
        ]);
    }

    public function testMediaRemovalCannotCarryAnUnappliedCaption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ImportMediaPlacement('cover', 'en', caption: 'Must not be silently ignored');
    }

    public function testSmallSourceCannotExpandBeyondTheConfiguredDocumentRowLimit(): void
    {
        $parser = new class implements ContentImporter {
            public function key(): string
            {
                return 'example.media-expansion';
            }

            public function contractVersion(): int
            {
                return 1;
            }

            public function parse(BoundedDocument $document, SourceScope $scope): ImportBatch
            {
                $media = [];
                for ($index = 0; $index < 128; ++$index) {
                    $media[] = new ImportMediaPlacement('gallery.' . $index, 'en');
                }
                $graphs = [];
                for ($index = 0; $index < 400; ++$index) {
                    $draft = new PublicationDraft(
                        $scope->publisher,
                        'example.untimed',
                        'en',
                        'Bounded item',
                        'bounded-' . $index,
                        '{"schema":"urn:example:untimed:1","data":{}}',
                    );
                    $graphs[] = new ImportGraph(new ImportPublication('event', (string) $index, $draft), media: $media);
                }

                return new ImportBatch($graphs, true, null);
            }
        };
        $preparation = new ImportPreparation(new ImporterRegistry([$parser]));
        $scope = new SourceScope(Identity::create(), Identity::create(), 'bounded', $parser->key());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('import.document_too_many_rows');
        $preparation->prepare(new BoundedDocument('{}'), $scope, static function (): void {});
    }

    #[DataProvider('invalidDetails')]
    public function testInvalidDetailsCannotBecomeModerationOrFreeFormLanguage(string $status, ?string $locale): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ContentDetails($status, $locale);
    }
}
