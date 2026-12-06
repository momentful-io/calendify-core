<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Doctrine\DBAL\ArrayParameterType;
use LogicException;

/** Current item-local read policy for SQL selection before LIMIT or counting. @internal */
final class PublicationReadPredicate
{
    /** @return array{string,array<string,mixed>,array<string,ArrayParameterType>} */
    public static function anonymous(bool $mainConsistency): array
    {
        $main = $mainConsistency ? PublicationQueries::mainAudience(false) : '1=1';

        return [
            "p.moderation_state='clear' AND p.state='published' AND p.visibility='public' AND (" . $main . ')',
            [],
            [],
        ];
    }

    /** @param array<string,true> $grants
     * @return array{string,array<string,mixed>,array<string,ArrayParameterType>}
     */
    public static function forAccount(AccountAuthority $account, array $grants, bool $mainConsistency): array
    {
        $parameters = $types = [];
        $private = self::privateGrants($grants, $parameters, $types);
        if (null !== $account->client) {
            throw new LogicException('catalogue.interactive_read_required');
        }
        $main = $mainConsistency ? PublicationQueries::mainAudience(true) : '1=1';
        $ordinary = "(p.state='published' AND p.visibility IN ('public','registered') AND (" . $main . '))';

        return ["p.moderation_state='clear' AND ((" . $private . ') OR ' . $ordinary . ')', $parameters, $types];
    }

    /** @param array<string,true> $grants
     * @param array<string,mixed> $parameters
     * @param array<string,ArrayParameterType> $types
     */
    private static function privateGrants(array $grants, array &$parameters, array &$types): string
    {
        if (isset($grants['global'])) {
            return '1=1';
        }
        $predicates = [];
        foreach (['publisher' => 'publisher_id', 'publication' => 'id'] as $scope => $column) {
            $ids = [];
            foreach (array_keys($grants) as $key) {
                if (str_starts_with($key, $scope . ':')) {
                    $ids[] = substr($key, strlen($scope) + 1);
                }
            }
            if ([] !== $ids) {
                $name = 'readScope' . $scope;
                $parameters[$name] = $ids;
                $types[$name] = ArrayParameterType::STRING;
                $predicates[] = 'p.' . $column . ' IN (:' . $name . ')';
            }
        }

        return [] === $predicates ? '0=1' : implode(' OR ', $predicates);
    }
}
