<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Value\Identity;

/** Per-request semantic edge set: current public identities/offsets, without text or presentation order.
 * @internal
 */
final class CollectionTimeInputs
{
    /** @var array<string, string> */
    private array $edges = [];

    /**
     * @param array<string, mixed> $parent
     * @param list<array<string, mixed>> $rows Current admitted edges; SQL locking follows the caller's transaction
     */
    public function record(array $parent, array $rows): void
    {
        foreach ($rows as $row) {
            $key = 'e' . bin2hex((string) $row['membership_uuid']);
            $encoded = json_encode([
                (string) Identity::fromBytes((string) $row['membership_uuid']),
                (string) Identity::fromBytes((string) $parent['public_uuid']),
                (string) Identity::fromBytes((string) $row['public_uuid']),
                null === $row['offset_days'] ? null : (string) $row['offset_days'],
                null === $row['offset_seconds'] ? null : (string) $row['offset_seconds'],
            ], \JSON_THROW_ON_ERROR);
            if (isset($this->edges[$key]) && $this->edges[$key] !== $encoded) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            $this->edges[$key] = $encoded;
        }
    }

    public function digest(): string
    {
        uksort($this->edges, static function (string $a, string $b): int {
            return strcmp($a, $b);
        });
        $hash = hash_init('sha256');
        hash_update($hash, "collection-time/1\n");
        foreach ($this->edges as $edge) {
            hash_update($hash, $edge . "\n");
        }

        return hash_final($hash, true);
    }
}
