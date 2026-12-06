<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Publishing;

use Calendify\Core\Api\Value\Identity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Fast invented metadata fixture, not a Core bulk import or occurrence-read proof. */
final class HeavyMemberships
{
    public static function seed(Connection $connection, Identity $publisher, string $calendar): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            throw new LogicException('synthetic.explicit_sql_guard_required');
        }
        $publisherId = (string) $connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$publisher->bytes()],
            [ParameterType::BINARY],
        );
        for ($batch = 0; $batch < 40; ++$batch) {
            $parameters = [];
            $types = [];
            for ($index = 0; $index < 500; ++$index) {
                array_push(
                    $parameters,
                    Identity::create()->bytes(),
                    $publisherId,
                    'invented-heavy-' . ($batch * 500 + $index),
                );
                array_push($types, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING);
            }
            $row = "(?,?,'content','calendify.event','public','published','en',?,'2026-10-25 12:00:00','2026-10-25 12:00:00')";
            $connection->executeStatement(
                'INSERT INTO publication (public_uuid,publisher_id,kind,type_key,visibility,state,default_locale,slug,created_at,updated_at) VALUES '
                . implode(',', array_fill(0, 500, $row)),
                $parameters,
                $types,
            );
        }
        $connection->executeStatement(
            "INSERT INTO content (id,attributes) SELECT id,'{\"schema\":\"urn:calendify:payload:content-event:1\",\"data\":{}}' FROM publication WHERE publisher_id=? AND slug LIKE 'invented-heavy-%'",
            [$publisherId],
        );
        $ids = $connection->fetchFirstColumn(
            "SELECT id FROM publication WHERE publisher_id=? AND slug LIKE 'invented-heavy-%' ORDER BY id",
            [$publisherId],
        );
        foreach (array_chunk($ids, 500) as $batch) {
            $parameters = [];
            $types = [];
            foreach ($batch as $position => $child) {
                array_push($parameters, Identity::create()->bytes(), $calendar, (string) $child, $position);
                array_push(
                    $types,
                    ParameterType::BINARY,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::INTEGER,
                );
            }
            $connection->executeStatement(
                'INSERT INTO collection_item (public_uuid,collection_id,child_id,position) VALUES ' . implode(
                    ',',
                    array_fill(0, \count($batch), '(?,?,?,?)'),
                ),
                $parameters,
                $types,
            );
        }
    }
}
