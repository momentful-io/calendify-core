<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Exception;

use Throwable;

/** Catch this contract in consumers; exception message text is diagnostic, not classification. */
interface Failure extends Throwable
{
    public function kind(): Value\FailureKind;

    public function publicCode(): string;

    /** Optional refinement for trusted Library handlers; unknown details fall back to kind/publicCode. */
    public function detailCode(): string;
}
