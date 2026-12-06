<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Tests\Fixtures\Time\ControlledTimeProvider;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PreparedRuleContractTest extends TestCase
{
    public function testBuiltinPreparationIdentitiesDoNotDependOnClassNames(): void
    {
        $versions = RuleRegistry::builtins()->preparationVersions();
        self::assertSame('calendify.builtin.fixed', $versions['calendify.fixed'][0]);
        self::assertSame('calendify.builtin.relative', $versions['calendify.relative'][0]);
        self::assertSame(
            'calendify.builtin.recurrence',
            $versions['calendify.recurrence'][0],
        );
        $timeVersion = 'synthetic-time-version';
        self::assertSame(
            hash(
                'sha256',
                json_encode(['evaluation-generation/1', $timeVersion, $versions], \JSON_THROW_ON_ERROR),
                true,
            ),
            RuleRegistry::builtins()->preparationIdentity($timeVersion),
        );
    }

    public function testNullAnchorKeepsTheFingerprintVectorAndPersonalContextIsExplicit(): void
    {
        $rule = $this->rule();
        $registry = new RuleRegistry([new FixedRuleProvider()]);
        self::assertSame(
            [
                'calendify.fixed' => [
                    'calendify.builtin.fixed',
                    '1',
                    '0.1',
                    'urn:calendify:payload:time-fixed:1',
                ],
            ],
            $registry->preparationVersions(),
            'Moving a class must not change prepared-state and cursor witnesses.',
        );
        $old = [
            (string) $rule->content,
            (string) $rule->series,
            'calendify.fixed',
            '1',
            '0.1',
            'urn:calendify:payload:time-fixed:1',
            $rule->fields,
            [],
        ];
        self::assertSame($old, $registry->inputs($rule));
        self::assertSame($old, $registry->inputs($rule->anchored(null)));
        $anchor = new RuleAnchor(
            Identity::create(),
            Identity::create(),
            CivilDate::fromString('2026-10-24'),
            'Europe/Berlin',
            PlacementPath::fromString((string) Identity::create()),
            0,
            0,
        );
        self::assertSame([...$old, $anchor->temporalInputs()], $registry->inputs($rule->anchored($anchor)));
    }

    private function rule(): RuleInput
    {
        $fields = FixedTimeDefinition::date('2026-11-01')->columns() + [
            'version' => '1',
            'calendar_key' => 'gregorian',
            'variant_key' => 'default',
            'rrule' => null,
            'offset_days' => null,
        ];

        return new RuleInput(
            Identity::create(),
            Identity::create(),
            'calendify.fixed',
            $fields,
            '{"schema":"urn:calendify:payload:time-fixed:1","data":{}}',
        );
    }

    public function testOptionalPreparationKeepsCommonMovedInOriginalAndExceptionSemantics(): void
    {
        $window = new ReadWindow(
            CivilDate::fromString('2026-12-01'),
            CivilDate::fromString('2026-12-02'),
            new DateTimeImmutable('2026-12-01T00:00:00Z'),
            new DateTimeImmutable('2026-12-02T00:00:00Z'),
        );
        foreach ([new FixedRuleProvider(), new ControlledTimeProvider()] as $provider) {
            $evaluator = new SeriesEvaluator(new RuleRegistry([$provider]));
            $rule = $this->rule();
            $evaluator->fingerprint($rule, [], 'test-time');
            $prepared = $evaluator->prepare($rule);
            $exceptions = [new OccurrenceException('unit', 'move', OccurrenceTime::date('2026-12-01', '2026-12-02'))];
            $slots = $evaluator->evaluatePrepared($prepared, null, $exceptions, $window);
            self::assertCount(1, $slots);
            self::assertSame('unit', $slots[0]->originalKey);
            self::assertSame('2026-12-01', $slots[0]->time->startDate);
            self::assertSame([],
                $evaluator->evaluatePrepared(
                    $prepared,
                    null,
                    [new OccurrenceException('unit', 'exclude', null)],
                    $window,
                ));
        }
    }

    public function testOnlyCollectionDescriptorsCanOptInToPersonalStarts(): void
    {
        self::assertFalse(
            (new TypeDefinition(
                'example.event',
                PublicationKind::Entry,
                'urn:example:event:1',
                'content.create',
                'event.manage',
                'content.publish',
            ))->personallyStartable,
        );
        $this->expectExceptionMessage('type.invalid_start_capability');
        new TypeDefinition(
            'example.event',
            PublicationKind::Entry,
            'urn:example:event:1',
            'content.create',
            'event.manage',
            'content.publish',
            personallyStartable: true,
        );
    }
}
