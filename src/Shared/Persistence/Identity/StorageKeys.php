<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Persistence\Identity;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Value\Identity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Storage conversion only: resolving a reference confers no authorization.
 * @internal
 */
final readonly class StorageKeys
{
    public function __construct(private Connection $connection) {}

    public function find(IdentityTable $table, Identity $identity): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT id FROM ' . $table->value . ' WHERE public_uuid = ?',
            [$identity->bytes()],
            [ParameterType::BINARY],
        );

        return false === $value ? null : $this->normalize($value);
    }

    /** Keep UNSIGNED BIGINT lossless even above PHP_INT_MAX. */
    private function normalize(mixed $value): string
    {
        if (!\is_int($value) && !\is_string($value)) {
            throw new EnvironmentFailure('storage.invalid_id');
        }
        $value = (string) $value;
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $value)
            || (20 === \strlen($value)
                && strcmp(
                    $value,
                    '18446744073709551615',
                ) > 0)) {
            throw new EnvironmentFailure('storage.invalid_id');
        }

        return $value;
    }

    public function uuid(IdentityTable $table, string $internalId): ?Identity
    {
        $value = $this->connection->fetchOne(
            'SELECT public_uuid FROM ' . $table->value . ' WHERE id = ?',
            [$this->normalize($internalId)],
            [ParameterType::STRING],
        );
        if (false === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new EnvironmentFailure('storage.invalid_uuid');
        }

        return Identity::fromBytes($value);
    }

    public function inserted(): string
    {
        return $this->normalize($this->connection->lastInsertId());
    }
}
