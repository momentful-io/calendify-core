<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Personal;

use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;

/** Restricted stream profiles that tests share; hosts build their own profiles with the constructor. */
final class StreamProfiles
{
    /**
     * Built-in events, sessions and entries below calendar, schedule and programme roots, with fixed and relative
     * times only. Recurrence providers stay classified but excluded.
     *
     * @param list<string> $collectionTypes Additional root collection types
     * @param list<string> $relativeProviders
     * @param list<string> $recurrenceProviders
     */
    public static function fixedAndRelative(
        array $collectionTypes = [],
        array $relativeProviders = ['calendify.relative'],
        array $recurrenceProviders = [],
    ): StreamProfile {
        return new StreamProfile(
            'fixed-and-relative/1',
            ['calendify.entry', 'calendify.event', 'calendify.session'],
            ['calendify.calendar', 'calendify.programme', 'calendify.schedule', ...$collectionTypes],
            ['calendify.fixed' => 'fixed']
                + array_fill_keys($relativeProviders, 'relative')
                + array_fill_keys($recurrenceProviders, 'recurrence'),
            ['fixed', 'relative'],
        );
    }
}
