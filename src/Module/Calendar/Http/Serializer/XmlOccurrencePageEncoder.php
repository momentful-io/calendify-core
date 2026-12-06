<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http\Serializer;

use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\Publishing\Dto\CatalogueOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use LogicException;
use stdClass;

/** Authorized fixed page shape; bounded incremental XML preserves every UTF-8 string. */
final class XmlOccurrencePageEncoder
{
    public function encode(
        CollectionOccurrencePage|CollectionHistoryPage|PersonalStreamPage|CatalogueOccurrencePage $page,
    ): string {
        $values = new OccurrencePageValues();
        $output = '';
        $root = match (true) {
            $page instanceof CollectionHistoryPage => 'calendarHistoryPage',
            $page instanceof CollectionOccurrencePage => 'calendarPage',
            $page instanceof CatalogueOccurrencePage => 'catalogueCalendarPage',
            default => 'personalStreamPage',
        };
        $this->append(
            '<?xml version="1.0" encoding="UTF-8"?><' . $root
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">',
            $output,
        );
        foreach ($values->metadata($page) as $name => $value) {
            $this->element($name, $value, $output, 2);
        }
        $this->append('<items>', $output);
        foreach ($page->items as $item) {
            $this->element('item', $values->item($item, $page->locale), $output, 3);
        }
        $this->append('</items>', $output);
        $this->element('nextCursor', $page->nextCursor, $output, 2);
        $this->append('</' . $root . '>', $output);

        return $output;
    }

    private function append(string $chunk, string &$output): void
    {
        $output .= $chunk;
    }

    private function element(string $name, mixed $value, string &$output, int $depth): void
    {
        if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_.-]*\z/', $name)) {
            throw new LogicException('calendar.invalid_xml_name');
        }
        if (null === $value) {
            $this->append('<' . $name . ' xsi:nil="true"/>', $output);

            return;
        }
        if (\is_array($value) || $value instanceof stdClass) {
            $this->container($name, $value, $output, $depth);

            return;
        }
        $this->text($name, $this->scalar($value), $output);
    }

    /** @param array<array-key, mixed>|stdClass $value */
    private function container(string $name, array|stdClass $value, string &$output, int $depth): void
    {
        $list = \is_array($value) && array_is_list($value);
        $members = $value instanceof stdClass ? get_object_vars($value) : $value;
        $this->append('<' . $name . '>', $output);
        foreach ($members as $key => $child) {
            $this->element($list ? 'item' : (string) $key, $child, $output, $depth + 1);
        }
        $this->append('</' . $name . '>', $output);
    }

    private function text(string $name, string $text, string &$output): void
    {
        $binary = preg_match('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $text);
        if (false === $binary) {
            throw new LogicException('calendar.invalid_xml_text');
        }
        $this->append('<' . $name . (1 === $binary ? ' encoding="base64"' : '') . '>', $output);
        for ($offset = 0, $length = \strlen($text); $offset < $length;) {
            // Base64 chunks align on three bytes; XML escaping never splits UTF-8.
            $chunk = 1 === $binary ? substr($text, $offset, 6144) : mb_strcut($text, $offset, 8192, 'UTF-8');
            if ('' === $chunk) {
                throw new LogicException('calendar.invalid_xml_text');
            }
            $encoded = 1 === $binary
                ? base64_encode($chunk)
                : str_replace(
                    "\r",
                    '&#13;',
                    htmlspecialchars($chunk, \ENT_XML1 | \ENT_QUOTES, 'UTF-8'),
                );
            $this->append($encoded, $output);
            $offset += \strlen($chunk);
        }
        $this->append('</' . $name . '>', $output);
    }

    private function scalar(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value), \is_string($value) => (string) $value,
            default => throw new LogicException('calendar.unexpected_xml_value'),
        };
    }
}
