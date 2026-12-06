<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Personal;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/**500 invented owner/mark rows; not registration or personal-action delivery acceptance. */
final class MarkedOwners
{
    public static function seed(Connection $connection, Identity $publication, string $internal): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            throw new LogicException('synthetic.explicit_sql_guard_required');
        }
        $parameters = [];
        $types = [];
        for ($index = 0; $index < 500; ++$index) {
            $username = 'InventedMarker' . $index;
            $email = strtolower($username) . '@example.invalid';
            array_push($parameters, Identity::create()->bytes(), $username, strtolower($username), $email, $email);
            array_push(
                $types,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::BINARY,
            );
        }
        $row = "(?,?,?,?,?,'active','2026-10-25 12:00:00','{\"schema\":\"urn:calendify:payload:account-profile:1\",\"data\":{}}','{\"schema\":\"urn:calendify:payload:account-preferences:1\",\"data\":{}}','2026-10-25 12:00:00')";
        $connection->executeStatement(
            'INSERT INTO account (public_uuid,username,username_key,email,email_key,state,activated_at,profile,preferences,created_at) VALUES '
            . implode(',', array_fill(0, 500, $row)),
            $parameters,
            $types,
        );
        $connection->executeStatement(
            "INSERT INTO personal_selection (account_id,kind,publication_id,target_key,created_at) SELECT id,'like',?,?,'2026-10-25 12:00:00' FROM account WHERE username LIKE 'InventedMarker%'",
            [$internal, SelectionTarget::publication($publication)->digest()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }
}
