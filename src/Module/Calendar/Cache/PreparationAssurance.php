<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Cache;

use Closure;

/** Replaceable classification assurance; never selects or authorizes occurrences.
 * @internal
 */
interface PreparationAssurance
{
    /**
     * @param Closure():array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int} $source
     *
     * @return array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int}
     */
    public function classification(string $root, Closure $source, bool $refresh = false): array;
}
