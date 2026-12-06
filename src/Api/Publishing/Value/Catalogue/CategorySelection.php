<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Catalogue;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** A bounded unordered UUID set, normalized before locking and mutation. */
final readonly class CategorySelection
{
    /** @var list<Identity> */
    public array $entries;

    /** @param array<array-key,mixed> $entries */
    public function __construct(array $entries = [])
    {
        if (!array_is_list($entries) || \count($entries) > 32) {
            throw new InvalidInput('category.invalid_selection');
        }
        $ordered = [];
        foreach ($entries as $entry) {
            if (!$entry instanceof Identity || isset($ordered[(string) $entry])) {
                throw new InvalidInput('category.invalid_selection');
            }
            $ordered[(string) $entry] = $entry;
        }
        ksort($ordered, \SORT_STRING);
        $this->entries = array_values($ordered);
    }
}
