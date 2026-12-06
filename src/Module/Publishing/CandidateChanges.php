<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

/** Transaction-local write effects consumed by Publishing; Calendar supplies the preparation implementation. @internal */
interface CandidateChanges
{
    /** Capture the old finite window before clearing readiness, including before source edge deletion.
     * @param list<string> $publications
     */
    public function changed(array $publications, bool $cacheOnly = false): void;

    /** Capture the affected child before an edge is removed or revised; a direct
     * membership edit is not a whole-graph source replacement.
     */
    public function membership(string $root, string $child): void;
}
