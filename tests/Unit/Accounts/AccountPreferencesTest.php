<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountPreferencesTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidPreferences(): iterable
    {
        yield 'locale injection' => [['locale' => 'en<script>']];
        yield 'timezone offset is not named zone' => [['timezone' => '+01:00']];
        yield 'invented timezone' => [['timezone' => 'Europe/Invented']];
        yield 'unknown theme' => [['theme' => 'auto']];
        yield 'unknown view' => [['view' => 'private']];
        yield 'invalid weekday' => [['weekStartsOn' => 7]];
    }

    public function testDefaultsArePrivateNotificationOptOutsAndDeviceSystemTheme(): void
    {
        $preferences = new AccountPreferences();
        self::assertSame('UTC', $preferences->timezone);
        self::assertSame('system', $preferences->theme);
        self::assertFalse($preferences->publicationNotifications);
        self::assertFalse($preferences->reminderNotifications);
        self::assertFalse($preferences->systemNotifications);
        self::assertSame(
            'Europe/Lisbon',
            (new AccountPreferences(locale: 'pt-PT', timezone: 'Europe/Lisbon'))->timezone,
        );
    }

    public function testUpcomingDefaultsUseTheViewersCivilDayWithoutChangingExplicitDateSemantics(): void
    {
        $now = new DateTimeImmutable('2026-11-01T00:30:00Z');
        $local = OccurrenceQuery::upcoming($now, 'Pacific/Honolulu', 'de');
        self::assertSame('2026-10-31', $local->dateFrom);
        self::assertSame('2027-01-29', $local->dateUntil);
        self::assertSame('de', $local->locale);
        self::assertSame('Pacific/Honolulu', $local->timezone);
        self::assertSame('2026-11-01', OccurrenceQuery::upcoming($now)->dateFrom);
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidPreferences')]
    public function testInvalidDefaultsCannotEnterSettings(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AccountPreferences(...$arguments);
    }
}
