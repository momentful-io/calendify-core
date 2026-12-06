<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\DependencyInjection;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use SensitiveParameter;

/** Compose the Core DBAL connection from validated typed policies without replacing a host connection.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class ConnectionFactory
{
    public static function connect(
        #[SensitiveParameter] string $url,
        int $statementTimeoutMilliseconds = 5000,
    ): Connection {
        if ($statementTimeoutMilliseconds < 0 || $statementTimeoutMilliseconds > 600000) {
            throw new InvalidInput('database.invalid_statement_timeout');
        }
        $parameters = (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql']))->parse($url);
        if ('pdo_mysql' !== ($parameters['driver'] ?? null)) {
            throw new InvalidInput('installation.unsupported_driver');
        }
        $parameters['charset'] = 'utf8mb4';
        $parameters['calendify_statement_timeout_ms'] = $statementTimeoutMilliseconds;
        $parameters['wrapperClass'] = ReaderConnection::class;

        return DriverManager::getConnection($parameters);
    }
}
