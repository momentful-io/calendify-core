<?php

declare(strict_types=1);

namespace Calendify\Core\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use RuntimeException;

/** Initial schema for common accounts, publishing, time and security state. */
final class Version202611160001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Common accounts, publishing, time, security and fixed public addresses';
    }

    public function isTransactional(): bool
    {
        return false; // MySQL/MariaDB DDL commits implicitly; progress is migration metadata.
    }

    /**
     * Doctrine requires this signature for explicit SQL migrations.
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Unsupported SQL profile.');
        $path = \dirname(__DIR__) . '/resources/migrations/Version202611160001.json';
        $raw = file_get_contents($path);
        if (false === $raw) {
            throw new RuntimeException('migration.resource_missing');
        }
        $statements = json_decode($raw, true, 16, \JSON_THROW_ON_ERROR);
        if (!\is_array($statements) || !array_is_list($statements)) {
            throw new RuntimeException('migration.invalid_resource');
        }
        foreach ($statements as $statement) {
            if (!\is_string($statement)) {
                throw new RuntimeException('migration.invalid_resource');
            }
            $this->addSql($statement);
        }
    }

    /**
     * Doctrine requires this signature even when downgrade is refused.
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Downgrade is unsupported; restore an approved backup into a compatible installation.');
    }
}
