<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Time\RuleExceptions;

/** Bounded page text batches with byte admission before buffered body/patch reads.
 * @internal
 */
final readonly class CalendarTexts
{
    public function __construct(private TextQueries $textQueries) {}

    /**
     * @param list<array<string, mixed>> $publications Distinct authorized root/page owners, at most 101
     *
     * @return array<string, array<string, array<string, mixed>>> Owner → locale → fields
     */
    public function load(array $publications, string $locale, bool $includeBody = true): array
    {
        $texts = $this->textQueries;

        return $includeBody ? $texts->load($publications, $locale) : $texts->summaries($publications, $locale);
    }

    /**
     * @param list<TemporalOccurrence> $occurrences Accepted page only
     * @param list<array<string,mixed>> $publications Admitted owners
     *
     * @return array<string, array<string, array<string, string|null>|null>> Logical identity digest → text overlay
     */
    public function overrides(array $occurrences, array $publications, bool $includeBody = true): array
    {
        if ([] === $occurrences) {
            return [];
        }
        [$targets, $suffix, $parameters, $types] = $this->textQueries->prepareOverrides($occurrences, $publications);
        $patches = [];
        $parser = new RuleExceptions();
        foreach (($this->textQueries)->overrideRows($suffix, $parameters, $types, $includeBody) as $row) {
            $texts = $parser->texts((string) $row['patch']);
            foreach ($targets[bin2hex((string) $row['public_uuid']) . ':' . $row['original_key']] as $digest) {
                $patches[$digest] = $texts;
            }
        }

        return $patches;
    }
}
