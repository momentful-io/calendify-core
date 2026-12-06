<?php

declare(strict_types=1);

// The fast lane never admits SQL fixtures, integration tests or a SQL connection.
if ('1' === getenv('CALENDIFY_TEST_SQL')) {
    throw new LogicException('The fast CI lane cannot enable SQL tests.');
}
putenv('CALENDIFY_TEST_SQL=0');
require \dirname(__DIR__) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    foreach (
        [
            'Calendify\\Core\\Tests\\Integration\\',
            'Calendify\\Core\\Tests\\Fixtures\\',
            'Doctrine\\DBAL\\Connection',
            'Doctrine\\DBAL\\DriverManager',
        ] as $prefix
    ) {
        if (str_starts_with($class, $prefix)) {
            throw new LogicException('Database/integration code is outside the fast CI selection: ' . $class);
        }
    }
}, prepend: true);
