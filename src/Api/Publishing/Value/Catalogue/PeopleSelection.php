<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Catalogue;

use Calendify\Core\Api\Exception\InvalidInput;

/** One ordered replacement with a finite admission bound and no ambiguous duplicate role/reference. */
final readonly class PeopleSelection
{
    /** @var list<PersonAssignment> */
    public array $entries;

    /** @param array<array-key,mixed> $entries Runtime admission to the typed ordered selection. */
    public function __construct(array $entries = [])
    {
        if (!array_is_list($entries) || \count($entries) > 100) {
            throw new InvalidInput('person.invalid_selection');
        }
        $seen = [];
        $validated = [];
        foreach ($entries as $entry) {
            if (!$entry instanceof PersonAssignment) {
                throw new InvalidInput('person.invalid_selection');
            }
            $key = (string) $entry->person . ':' . $entry->role;
            if (isset($seen[$key])) {
                throw new InvalidInput('person.duplicate_assignment');
            }
            $seen[$key] = true;
            $validated[] = $entry;
        }
        $this->entries = $validated;
    }
}
