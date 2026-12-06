<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

/** Optional declarative enum predicates; Core owns SQL, current policy and final paging. */
interface QueryableTypeProvider extends PublicationTypeProvider
{
    /** @return iterable<EnumQueryAttribute> */
    public function queryAttributes(): iterable;
}
