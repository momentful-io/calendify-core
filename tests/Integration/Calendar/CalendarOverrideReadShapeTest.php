<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Calendar;

use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Time\RuleOverrides;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleExceptions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CalendarOverrideReadShapeTest extends TestCase
{
    public function testTemporalAndCardShapesKeepFullPatchGuardsAndIndependentSourceVerification(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $scenario = new PublicationScenario();
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(
            queryGate: $recording,
            classificationCache: ClassificationCacheMode::OnWrite,
        );
        try {
            $factory = new CoreServices($connection, $scenario->accounts->clock);
            $event = $scenario->event();
            $root = $scenario->calendar();
            $rules = $connection->fetchAllAssociative(
                'SELECT * FROM time_rule WHERE content_id=?',
                [$scenario->internal($event->id)],
            );
            $patch = json_encode([
                'schema' => 'urn:calendify:payload:occurrence-patch:1',
                'data' => [
                    'texts' => [
                        'en' => ['title' => 'Override title', 'summary' => '', 'body' => str_repeat('e', 40000)],
                        'de' => ['body' => str_repeat('d', 8000)],
                        'de-AT' => ['title' => 'Instanz'],
                    ],
                ],
            ], \JSON_THROW_ON_ERROR);
            // Approved synthetic authored exception fixture precedes real Core membership/classification maintenance.
            $connection->insert(
                'occurrence_override',
                [
                    'public_uuid' => Identity::create()->bytes(),
                    'rule_id' => $rules[0]['id'],
                    'original_key' => 'unit',
                    'action' => 'replace',
                    'patch' => $patch,
                ],
                ['public_uuid' => ParameterType::BINARY],
            );
            $normalizer = InjectedServices::make(
                SeriesDefinitions::class,
                [$connection, new SeriesEvaluator(new RuleRegistry([new FixedRuleProvider()]))],
            );
            $connection->transactional(function () use ($connection, $normalizer, $rules): void {
                $full = InjectedServices::make(RuleOverrides::class, [$connection])->load($rules);
                $lean = InjectedServices::make(RuleOverrides::class, [$connection, true])->load($rules);
                self::assertEquals(
                    $normalizer->normalizeExceptions($full['r' . $rules[0]['id']]),
                    $normalizer->normalizeExceptions($lean['r' . $rules[0]['id']]),
                );
                self::assertGreaterThan(48000, \strlen($full['r' . $rules[0]['id']][0]['patch']));
                self::assertLessThan(200, \strlen($lean['r' . $rules[0]['id']][0]['patch']));
            });
            self::assertNotEmpty(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'JSON_REMOVE(patch'),
                ),
            );
            $factory->resources()->collections->attach(
                $scenario->owner,
                Identity::create(),
                new MembershipDraft($root->id, $event->id),
                $scenario->version($root->id),
            );
            $query = new OccurrenceQuery('2026-11-01', '2026-11-03', locale: 'de-AT');
            $key = str_repeat('synthetic-override-shape-', 3);
            $full = $factory->collectionOccurrences($key)->read(null, $root->id, $query);
            self::assertSame(str_repeat('d', 8000), $full->items[0]->publication->body);
            $recording->statements = [];
            // Temporal projection was exercised above; a ready hit may reuse those completed facts.
            // Current card hydration must still omit bodies and preserve explicit empty fields.
            $summary = $factory->collectionOccurrences($key)->read(
                null,
                $root->id,
                $query->withRepresentation(PublicationReadShape::Summary),
            );
            self::assertSame('Instanz', $summary->items[0]->publication->title);
            self::assertSame('', $summary->items[0]->publication->summary);
            self::assertNull($summary->items[0]->publication->body);
            self::assertNotEmpty(
                array_filter(
                    $recording->statements,
                    static fn(string $sql): bool => str_contains($sql, 'JSON_OBJECTAGG(patch_locales.locale'),
                ),
            );
            foreach ([new ReadPolicy(), new ReadPolicy(FreshnessPolicy::VerifyOnRead)] as $policy) {
                $exports = $factory->publicationExports(
                    CoreServices::publicationFormatter(
                        static fn(Identity $id, string $kind): string => 'https://calendar.example.invalid/' . $kind
                            . '/' . $id,
                    ),
                    $policy,
                );
                foreach (['ics', 'rss', 'atom'] as $format) {
                    $output = $exports->exportCollection(null, $root->id, $query, $format);
                    self::assertSame(1, $output->eventCount);
                    self::assertStringContainsString('Instanz', $output->body);
                    self::assertStringNotContainsString(str_repeat('d', 8000), $output->body);
                }
            }
            $connection->executeStatement(
                "UPDATE occurrence_override SET patch=JSON_SET(patch,'$.data.texts.en.body',123),version=version+1",
            );
            $this->expectException(InvalidArgumentException::class);
            $factory
                ->collectionOccurrences($key, new ReadPolicy(FreshnessPolicy::VerifyOnRead))
                ->read(null, $root->id, $query->withRepresentation(PublicationReadShape::Summary));
        } finally {
            $connection->close();
            $scenario->connection->close();
        }
    }

    public function testNativeJsonSummaryProjectionPreservesAllLocaleAndNullSemanticsWithoutBodyBytes(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $connection = SyntheticDatabase::recreate();
        try {
            $queries = new TextQueries($connection);
            $parser = new RuleExceptions();
            foreach (
                [
                    null,
                    [],
                    [
                        'en' => null,
                        'de' => ['body' => str_repeat('b', 30000)],
                        'de-AT' => ['title' => '', 'summary' => null, 'body' => str_repeat('ü', 10000)],
                        'fr' => ['summary' => 'Résumé', 'body' => null],
                    ],
                ] as $texts
            ) {
                $data = null === $texts ? new stdClass() : ['texts' => (object) $texts];
                $raw = json_encode(['schema' => 'urn:calendify:payload:occurrence-patch:1', 'data' => $data],
                    \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
                $suffix = ' FROM (SELECT ? public_uuid) r CROSS JOIN (SELECT ? original_key,? patch) v';
                $full = $queries->overrideRows($suffix, ['invented-uuid', 'unit', $raw], []);
                $lean = $queries->overrideRows($suffix, ['invented-uuid', 'unit', $raw], [], false);
                $expected = $parser->texts($full[0]['patch']);
                foreach ($expected as &$fields) {
                    if (null !== $fields) {
                        unset($fields['body']);
                    }
                }
                unset($fields);
                $actual = $parser->texts($lean[0]['patch']);
                ksort($expected, \SORT_STRING);
                ksort($actual, \SORT_STRING);
                self::assertSame($expected, $actual);
                self::assertLessThan(1000, \strlen($lean[0]['patch']));
                self::assertSame('unit', $lean[0]['original_key']);
            }
        } finally {
            $connection->close();
        }
    }
}
