<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Http;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;

/** Effective server-selected view policy; independent of authentication and representation data. */
final class ReadPolicyHeaders
{
    /** @return array<string,string> */
    public static function from(?ReadPolicy $policy): array
    {
        return null === $policy
            ? []
            : [
                'Calendify-Freshness' => $policy->freshness->value,
                'Calendify-Pagination' => $policy->pagination->value,
                'Calendify-Read-Checks' => [] === $policy->checks->selected
                    ? 'none'
                    : implode(
                        ',',
                        $policy->checks->selected,
                    ),
            ];
    }
}
