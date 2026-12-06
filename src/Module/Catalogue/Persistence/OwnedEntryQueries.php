<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Persistence;

use Calendify\Core\Api\Publishing\Dto\CatalogueDateFilter;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Indexed owned identities and fixed-time scalar selection, without result hydration. @internal */
final readonly class OwnedEntryQueries
{
    private string $source;
    /** @var array<string,mixed> */
    private array $parameters;
    /** @var array<string,ParameterType|ArrayParameterType> */
    private array $types;

    /** @param array{string,array<string,mixed>,array<string,ParameterType|ArrayParameterType>} $selection
     * @param array{string,array<string,mixed>,array<string,ArrayParameterType>} $read
     */
    public function __construct(private Connection $connection, array $selection, array $read)
    {
        $this->source = $selection[0] . ' AND (' . $read[0] . ')';
        $this->parameters = $selection[1] + $read[1];
        $this->types = $selection[2] + $read[2];
    }

    /** Indicate whether a matching owned entry needs canonical provider/exception evaluation. */
    public function hasComplexTime(): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT p.id' . $this->source . (' AND (
            (SELECT COUNT(*) FROM ' . Tables::TIME_RULE . ' r WHERE r.content_id=p.id AND r.shape<>\'relative\')>1
            OR EXISTS(SELECT 1 FROM ' . Tables::TIME_RULE . ' r WHERE r.content_id=p.id AND r.shape<>\'relative\' AND (r.read_supported<>1 OR r.provider_key<>\'calendify.fixed\'))
            OR EXISTS(SELECT 1 FROM ' . Tables::TIME_RULE . ' r JOIN ' . Tables::OCCURRENCE_OVERRIDE
                . ' o ON o.rule_id=r.id WHERE r.content_id=p.id AND r.shape<>\'relative\')) LIMIT 1'),
            $this->parameters,
            $this->types,
        );
    }

    /** Count at most cap plus one matches solely to describe the result. */
    public function total(int $cap, ?CatalogueDateFilter $dates): int
    {
        [$condition, $parameters] = $this->dateCondition($dates);
        $join = null === $dates
            ? ''
            : (' AND EXISTS(SELECT 1 FROM ' . Tables::TIME_RULE . ' r WHERE r.content_id=p.id AND ') . $condition . ')';

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT p.id' . $this->source . $join . ' LIMIT ' . ($cap + 1) . ') matches',
            $this->parameters + $parameters,
            $this->types,
        );
    }

    /** @return array{string,array<string,mixed>} */
    private function dateCondition(?CatalogueDateFilter $dates): array
    {
        if (null === $dates) {
            return ['1=1', []];
        }
        $window = $dates->boundaryWindow();
        $parameters = [];
        $predicates = [];
        foreach (
            [
                'date' => ['start_date', 'end_date'],
                'zoned' => ['start_utc', 'end_utc'],
            ] as $shape => [$start, $end]
        ) {
            $key = 'filter' . $shape;
            $boundary = $dates->before ?? $dates->from;
            $parameters[$key . 'From'] = 'date' === $shape
                ? $boundary
                : $dates
                    ->boundaryInstant($window)->format('Y-m-d H:i:s.u');
            if (null !== $dates->before) {
                $condition = 'r.' . $start . '<:' . $key . 'From';
            } else {
                $condition = 'starts' === $dates->mode
                    ? 'r.' . $start . '>=:' . $key . 'From'
                    : '(r.' . $end . '>:' . $key . 'From OR (r.' . $end . ' IS NULL AND r.' . $start . '>=:' . $key
                    . 'From))';
                if (null !== $dates->through) {
                    $parameters[$key . 'Until'] = 'date' === $shape ? (string) $window->evaluation->dateUntil
                        : $window->utcUntil->format('Y-m-d H:i:s.u');
                    $condition .= ' AND r.' . $start . '<:' . $key . 'Until';
                }
            }
            $predicates[] = "(r.shape='" . $shape . "' AND " . $condition . ')';
        }

        return ['(' . implode(' OR ', $predicates) . ')', $parameters];
    }

    /** Read a bounded ordered prefix of one time shape, independently of the total cap.
     * @param array{value:string,tie:int,uuid:string}|null $after positive tie includes all equals, zero compares UUID, negative skips equals
     *
     * @return list<array<string,mixed>>
     */
    public function page(string $shape, int $limit, ?array $after, ?CatalogueDateFilter $dates): array
    {
        $parameters = $this->parameters;
        $types = $this->types;
        if ('unknown' === $shape) {
            $where = (' AND NOT EXISTS(SELECT 1 FROM ' . Tables::TIME_RULE
                . ' r WHERE r.content_id=p.id AND r.shape<>\'relative\')');
            $column = 'p.created_at';
            $select = 'NULL shape,NULL start_date,NULL end_date,NULL start_utc,NULL end_utc';
            $order = 'p.created_at DESC,p.public_uuid';
            $direction = '<';
            if (null !== $dates) {
                return [];
            }
        } else {
            [$condition, $dateParameters] = $this->dateCondition($dates);
            $parameters += $dateParameters;
            $parameters['fixedShape'] = $shape;
            $where = " AND r.provider_key='calendify.fixed' AND r.read_supported=1 AND r.shape=:fixedShape AND "
                . $condition;
            $column = 'date' === $shape ? 'r.start_date' : 'r.start_utc';
            $select = 'r.shape,r.start_date,r.end_date,r.start_utc,r.end_utc';
            $order = $column . ',p.public_uuid';
            $direction = '>';
        }
        if (null !== $after) {
            $parameters['afterValue'] = $after['value'];
            $equal = match ($after['tie']) {
                1 => '1=1',
                -1 => '0=1',
                default => 'p.public_uuid>:afterUuid',
            };
            if (0 === $after['tie']) {
                $parameters['afterUuid'] = $after['uuid'];
                $types['afterUuid'] = ParameterType::BINARY;
            }
            $where .= ' AND (' . $column . $direction . ':afterValue OR (' . $column . '=:afterValue AND ' . $equal
                . '))';
        }
        $source = 'unknown' === $shape
            ? $this->source
            : str_replace(
                ' WHERE 1=1',
                ' JOIN ' . Tables::TIME_RULE . ' r ON r.content_id=p.id WHERE 1=1',
                $this->source,
            );

        return $this->connection->fetchAllAssociative(
            'SELECT p.id,p.public_uuid,p.version,p.created_at,' . $select . $source . $where . ' ORDER BY ' . $order
            . ' LIMIT ' . $limit,
            $parameters,
            $types,
        );
    }
}
