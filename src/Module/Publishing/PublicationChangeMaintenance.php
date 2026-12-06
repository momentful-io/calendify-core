<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

/** Transaction-local write effects consumed by Publishing; Calendar supplies the preparation implementation. @internal */
interface PublicationChangeMaintenance
{
    /** @param list<string> $ids Changed publications, including affected collection roots. */
    public function invalidate(array $ids, bool $candidateChanges = true): void;

    /** Capture only sealed, current grouping before a pure leaf visibility mutation.
     * Existing root source fences serialize other members and edge changes.
     *
     * @param array<string,mixed> $before
     *
     * @return array<string,array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}>
     */
    public function captureVisibility(array $before): array;

    /** Remember grouping after the visibility invalidation; later unrelated invalidation removes it.
     * @param array<string,mixed> $before
     * @param array<string,array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}> $saved
     */
    public function retainVisibility(array $before, string $visibility, array $saved): void;
}
