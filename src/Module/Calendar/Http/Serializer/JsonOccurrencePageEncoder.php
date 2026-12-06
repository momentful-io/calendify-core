<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http\Serializer;

use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\Publishing\Dto\CatalogueOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;

/** Explicit authorized page representation; serialization preserves the admitted complete page. */
final class JsonOccurrencePageEncoder
{
    private const int OPTIONS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;

    public function encode(
        CollectionOccurrencePage|CollectionHistoryPage|PersonalStreamPage|CatalogueOccurrencePage $page,
    ): string {
        $values = new OccurrencePageValues();
        $output = substr(json_encode($values->metadata($page), self::OPTIONS), 0, -1) . ',"items":[';
        // Encode one closed Core item at a time, without a second full page representation.
        foreach ($page->items as $index => $item) {
            if (0 !== $index) {
                $output .= ',';
            }
            $output .= json_encode($values->item($item, $page->locale), self::OPTIONS);
        }

        return $output . '],"nextCursor":' . json_encode($page->nextCursor, self::OPTIONS) . '}';
    }
}
