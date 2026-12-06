<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;

/** Owner intent after current visibility: follow reasons, exact marks, paths and ignores.
 * @internal
 */
final class PersonalSourcePolicy
{
    /**
     * @param array<string, true> $follows
     * @param array<string, array<string, array<string, mixed>>> $graphs
     * @param list<PersonalSelectionSource> $selected
     * @param array<string, array<string, mixed>> $metadata
     *
     * @return array{array<string, array<string, mixed>>, array<string, true>}
     */
    public function publicContents(
        array $follows,
        array $graphs,
        PersonalIgnoreSet $ignores,
        array $selected,
        array $metadata,
    ): array {
        $public = [];
        $whole = [];
        foreach (array_keys($follows) as $root) {
            foreach ($graphs[$root] as $row) {
                if (!$row['requires_anchor']
                    && !$ignores->publication(
                        Identity::fromBytes((string) $row['public_uuid']),
                    )) {
                    $key = 'p' . $row['id'];
                    $public[$key] = $row;
                    $whole[$key] = true;
                }
            }
        }

        foreach ($selected as $selection) {
            if (null === $selection->runKey) {
                $key = 'p' . $selection->publicationKey;
                $public[$key] = $metadata[$key];
                if (null === $selection->seriesKey) {
                    $whole[$key] = true;
                }
            }
        }

        return [$public, $whole];
    }

    /**
     * @param list<PersonalSelectionSource> $sources
     * @param array<string, PersonalRunSource> $runs
     * @param array<string, array<string, array<string, mixed>>> $graphs
     * @param array<string, array<string, mixed>> $metadata
     *
     * @return list<PersonalSelectionSource>
     */
    public function selected(
        array $sources,
        array $runs,
        array $graphs,
        array $metadata,
        PersonalIgnoreSet $ignores,
    ): array {
        $selected = [];
        foreach ($sources as $source) {
            $row = $metadata['p' . $source->publicationKey] ?? null;
            if (!\in_array($source->kind, ['like', 'agenda'], true) || null === $row || 'content' !== $row['kind']
                || $ignores->target($source->target)) {
                continue;
            }
            if (null !== $source->runKey && !$this->personalPath($source, $runs, $graphs)) {
                continue;
            }
            $selected[] = $source;
        }

        return $selected;
    }

    /**
     * @param array<string, PersonalRunSource> $runs
     * @param array<string, array<string, array<string, mixed>>> $graphs
     */
    private function personalPath(PersonalSelectionSource $selection, array $runs, array $graphs): bool
    {
        $run = $runs['r' . $selection->runKey] ?? null;
        if (null === $run) {
            return false;
        }
        $path = (string) $selection->target->path;
        $row = $graphs['p' . $run->collectionKey][$path] ?? null;

        return null !== $row && (string) $row['id'] === $selection->publicationKey;
    }
}
