<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Importing;

use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportBatch;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Extension\Contract\Import\SourceScope;
use Calendify\Core\Module\Importing\ImportRunCheckpoint;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportRunCheckpointTest extends TestCase
{
    /** @return iterable<string, array{string, mixed, string}> */
    public static function invalidControlState(): iterable
    {
        yield 'beyond applied graph count' => ['nextGraph', 1, 'import.invalid_checkpoint'];
        yield 'negative cursor' => ['nextGraph', -1, 'payload.invalid'];
        yield 'source revision zero' => ['sourceVersion', '0', 'payload.invalid'];
        yield 'overflow source revision' => ['sourceVersion', '18446744073709551616', 'import.invalid_checkpoint'];
        yield 'source revision regression' => ['sourceVersion', '1', 'import.invalid_checkpoint'];
        yield 'input incomplete without continuation' => ['inputComplete', false, 'import.invalid_checkpoint'];
        yield 'unknown control field' => ['targetBodies', ['must not persist'], 'payload.invalid'];
        yield 'private identifiers are not warning codes' => ['warnings', ['private-child-id'], 'payload.invalid'];
    }

    public function testCodecKeepsFullUnsignedSourceRevisionsAndHasNoContentOrTargetManifest(): void
    {
        $checkpoint = ImportRunCheckpoint::initial(self::scope()->format, self::plan(), '18446744073709551615');
        $decoded = ImportRunCheckpoint::decode($checkpoint->encode());
        self::assertSame($checkpoint->data, $decoded->data);
        self::assertSame('18446744073709551615', $decoded->data['sourceVersion']);
        self::assertSame(
            [
                'importerKey',
                'formatVersion',
                'manifestHash',
                'normalizationHash',
                'initialSourceVersion',
                'sourceVersion',
                'nextGraph',
                'graphCount',
                'inputComplete',
                'continuation',
            ],
            array_keys($decoded->data),
        );
    }

    private static function scope(): SourceScope
    {
        return new SourceScope(
            Identity::fromString('11111111-1111-4111-8111-111111111111'),
            Identity::fromString('22222222-2222-4222-8222-222222222222'),
            'invented-source',
            'synthetic.nodes:1',
        );
    }

    private static function plan(): ImportPlan
    {
        return new ImportPlan(new ImportBatch([], true, null), str_repeat('a', 32), str_repeat('b', 32));
    }

    public function testOpaqueCompletionWarningsSurviveCheckpointResumeAndSourceAdvance(): void
    {
        $graph = new ImportGraph(
            new ImportPublication(
                'event_list',
                '100',
                new PublicationDraft(
                    self::scope()->publisher,
                    'calendify.calendar',
                    'en',
                    'Invented calendar',
                    'invented-calendar',
                    '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                ),
            ),
        );
        $plan = new ImportPlan(new ImportBatch([$graph], true, null), str_repeat('a', 32), str_repeat('b', 32));
        $checkpoint = ImportRunCheckpoint::initial(self::scope()->format, $plan, '2')->advanced(
            '3',
            ['visibility.inheritance_skipped', 'visibility.inheritance_skipped'],
        );
        $resumed = ImportRunCheckpoint::decode($checkpoint->encode())->withSourceVersion('4');
        self::assertSame(['visibility.inheritance_skipped'], $resumed->data['warnings'] ?? []);
        self::assertSame(1, $resumed->data['nextGraph']);
        self::assertSame('4', $resumed->data['sourceVersion']);
    }

    #[DataProvider('invalidControlState')]
    public function testInvalidControlStateCannotBecomeSuccessfulProgress(
        string $field,
        mixed $value,
        string $diagnostic,
    ): void {
        $document = json_decode(
            ImportRunCheckpoint::initial(self::scope()->format, self::plan(), '2')->encode(),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        $document['data'][$field] = $value;
        $this->expectException(
            'payload.invalid' === $diagnostic ? InvalidArgumentException::class : DomainException::class,
        );
        $this->expectExceptionMessage($diagnostic);
        ImportRunCheckpoint::decode(json_encode($document, \JSON_THROW_ON_ERROR));
    }

    public function testRetiredSchemaSelectorIsUnsupportedRatherThanReinterpreted(): void
    {
        $this->expectExceptionMessage('payload.wrong_selector');
        ImportRunCheckpoint::decode('{"schema":"urn:calendify:payload:import-checkpoint:2","data":{}}');
    }

    public function testSameRawBytesCannotSilentlyAdoptDifferentNormalization(): void
    {
        $checkpoint = ImportRunCheckpoint::initial(self::scope()->format, self::plan(), '2');
        $changed = new ImportPlan(new ImportBatch([], true, null), str_repeat('a', 32), str_repeat('c', 32));
        $this->expectExceptionMessage('import.normalization_changed');
        $checkpoint->requirePlan(self::scope()->format, $changed);
    }

    public function testAdvancementRejectsANoncanonicalRevisionBeforeItCanBeEncoded(): void
    {
        $graph = new ImportGraph(
            new ImportPublication(
                'event_list',
                '100',
                new PublicationDraft(
                    self::scope()->publisher,
                    'calendify.calendar',
                    'en',
                    'Invented calendar',
                    'invented-calendar',
                    '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                ),
            ),
        );
        $plan = new ImportPlan(new ImportBatch([$graph], true, null), str_repeat('a', 32), str_repeat('b', 32));
        $checkpoint = ImportRunCheckpoint::initial(self::scope()->format, $plan, '2');
        self::assertSame(1, $checkpoint->advanced('3')->data['nextGraph']);
        $this->expectExceptionMessage('import.invalid_checkpoint');
        $checkpoint->advanced('2.0');
    }
}
