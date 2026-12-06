<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Civil;

/** Closed choice for resolving an ambiguous local wall time; gaps remain explicit validation failures. */
enum FoldPolicy: string
{
    case Earlier = 'earlier';
    case Later = 'later';
    case Reject = 'reject';
}
