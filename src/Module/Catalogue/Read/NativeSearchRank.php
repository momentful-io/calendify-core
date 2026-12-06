<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Paging\NativeScore;

/** One exact native position for optimized and independently admitted search. @internal */
final class NativeSearchRank
{
    /** @param array<string,mixed> $candidate
     * @param array<string,mixed> $row
     *
     * @return array{int,string,string,string}
     */
    public static function position(array $candidate, array $row): array
    {
        $order = NativeScore::key((float) $candidate['score']);

        return [0, $order, (string) Identity::fromBytes((string) $row['public_uuid']), (string) $row['kind']];
    }
}
