<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Configuration\ExportPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Integration\Http\OccurrenceQueryInput;
use Calendify\Core\Tests\Fixtures\Shared\PolicyConfiguration;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpFoundation\Request;

final class ExportPolicyTest extends TestCase
{
    public function testSymfonyOperatorSettingsNormalizeAllExportLimitsAndRollingHorizons(): void
    {
        $configuration = PolicyConfiguration::core([
            'exports' => [
                'enabled' => true,
                'limits' => [
                    'ics' => ['default' => 2700, 'calendify.schedule' => null],
                    'atom' => ['calendify.calendar' => 71],
                ],
                'ics_past_weeks' => 7,
                'ics_future_months' => 24,
                'feed_past_months' => 5,
                'feed_items' => null,
            ],
        ])['exports'];
        $policy = new ExportPolicy(
            $configuration['limits'], $configuration['ics_past_weeks'], $configuration['ics_future_months'],
            $configuration['feed_past_months'], $configuration['feed_items'],
        );
        self::assertSame([7, 24, 5, null],
            [$policy->icsPastWeeks, $policy->icsFutureMonths, $policy->feedPastMonths, $policy->feedItems]);
        self::assertSame(2700, $policy->limit('ics', 'calendify.event', false));
        self::assertNull($policy->limit('ics', 'calendify.schedule', false));
        self::assertSame(71, $policy->limit('atom', 'calendify.calendar', true));
    }

    public function testRollingProfilesAndExplicitArchivesUseDifferentDateScopesWithCalendarMonthClamping(): void
    {
        $now = new DateTimeImmutable('2028-02-29T12:00:00Z');
        $policy = new ExportPolicy();
        $rolling = OccurrenceQuery::forExport($now);
        self::assertTrue($rolling->rollingExport);
        self::assertSame('2028-02-01', $rolling->dateFrom);
        self::assertSame('2029-02-28', $rolling->dateUntil);
        $feed = $policy->window($rolling, $now, 'rss');
        self::assertSame('2027-12-29', $feed->dateFrom);
        self::assertSame('2028-03-01', $feed->dateUntil);
        self::assertSame('2027-02-28', (string) CivilDate::fromString('2027-01-31')->plusMonths(1));
        $archive = new OccurrenceQuery('2020-01-01', '2020-02-01');
        self::assertSame($archive, $policy->window($archive, $now, 'ics'));
        $request = new Request(['dateFrom' => '2020-01-01', 'dateUntil' => '2020-02-01']);
        $explicit = OccurrenceQueryInput::forExport($request, $rolling, $now);
        self::assertFalse($explicit->rollingExport);
        self::assertSame('2020-01-01', $explicit->dateFrom);
        self::assertSame('2020-02-01', $explicit->dateUntil);
        $custom = (new ExportPolicy(icsPastWeeks: 1, icsFutureMonths: 24))->window($rolling, $now, 'ics');
        self::assertSame('2028-02-22', $custom->dateFrom);
        self::assertSame('2030-02-28', $custom->dateUntil);
    }

    public function testFormatTypeAndUnlimitedOverridesPreserveCompleteScopeDefaults(): void
    {
        $defaults = new ExportPolicy();
        self::assertSame(1500, $defaults->limit('ics', 'calendify.event', false));
        self::assertSame(1000, $defaults->limit('ics', 'calendify.calendar', true));
        self::assertSame(1500, $defaults->limit('ics', 'calendify.schedule', false));
        self::assertSame(1500, $defaults->limit('ics', 'calendify.programme', false));
        self::assertSame(200, $defaults->limit('rss', 'calendify.calendar', true));
        self::assertSame(200, $defaults->limit('atom', 'calendify.calendar', true));
        self::assertNull($defaults->limit('rss', 'calendify.schedule', false));
        $custom = new ExportPolicy(
            ['ics' => ['default' => 2500, 'calendify.schedule' => null], 'rss' => ['calendify.calendar' => 75]],
            feedItems: 50,
        );
        self::assertSame(2500, $custom->limit('ics', 'calendify.calendar', false));
        self::assertNull($custom->limit('ics', 'calendify.schedule', false));
        self::assertSame(75, $custom->limit('rss', 'calendify.calendar', true));
        self::assertSame(50, $custom->limit('atom', 'calendify.calendar', true));
    }

    public function testAdditionalFormatsHaveAnExplicitFallbackWithFormatAndTypeOverrides(): void
    {
        $defaults = new ExportPolicy();
        self::assertSame(1000, $defaults->limit('example.csv', 'example.note', false));
        self::assertSame(1000, $defaults->limit('example.csv', 'example.note', true));
        $policy = new ExportPolicy(['csv' => ['default' => 7, 'example.note' => null]], additionalFormatItems: 19);
        self::assertSame(7, $policy->limit('csv', 'example.other', false));
        self::assertNull($policy->limit('csv', 'example.note', false));
        self::assertSame(19, $policy->limit('example.csv', 'example.note', true));
        self::assertNull((new ExportPolicy(additionalFormatItems: null))->limit('csv', 'example.note', false));
        // A custom fallback cannot alter supplied-format policy.
        self::assertSame(1000, $policy->limit('ics', 'calendify.calendar', false));
        self::assertSame(1500, $policy->limit('ics', 'calendify.event', false));
        self::assertSame(200, $policy->limit('atom', 'example.note', true));
        self::assertNull($policy->limit('rss', 'example.note', false));
        self::assertSame(1000, PolicyConfiguration::core()['exports']['additional_format_items']);
        foreach ([19, null] as $limit) {
            $configured = PolicyConfiguration::core(['exports' => ['additional_format_items' => $limit]]);
            self::assertSame($limit, $configured['exports']['additional_format_items']);
        }
    }

    public function testInvalidAdditionalFormatLimitsAreRefusedByTypedPolicyAndSymfonyConfiguration(): void
    {
        foreach ([0, -1] as $limit) {
            try {
                new ExportPolicy(additionalFormatItems: $limit);
                self::fail('A nonpositive count must not disable the limit.');
            } catch (InvalidInput $failure) {
                self::assertSame('export.invalid_policy', $failure->detailCode());
            }
        }
        foreach ([0, -1, '2', true, []] as $limit) {
            try {
                PolicyConfiguration::core(['exports' => ['additional_format_items' => $limit]]);
                self::fail('Configuration must require a positive integer or explicit null.');
            } catch (InvalidConfigurationException $failure) {
                self::assertStringContainsString('Additional format item limit', $failure->getMessage());
            }
        }
    }
}
