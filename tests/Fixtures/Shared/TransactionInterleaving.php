<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Closure;
use RuntimeException;

/** Make one actual Core transaction take its schema snapshot before the other write commits. */
final class TransactionInterleaving
{
    /**
     * @param Closure(): string $first
     * @param Closure(InstallationQueryGate): string $second
     *
     * @return list<string>
     */
    public static function afterSnapshot(
        Closure $first,
        Closure $second,
        string $queryPrefix = 'SELECT normalization_policy, storage_contract, maintenance',
    ): array {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if (false === $pair) {
            throw new RuntimeException('test.socket_failed');
        }
        try {
            return ParallelWorkers::run([
                static function () use ($pair, $first): string {
                    fclose($pair[1]);
                    stream_set_timeout($pair[0], 10);
                    if ("snapshot\n" !== fgets($pair[0])) {
                        throw new RuntimeException('test.snapshot_not_started');
                    }
                    $result = $first();
                    fwrite($pair[0], "committed\n");
                    fclose($pair[0]);

                    return $result;
                },
                static function () use ($pair, $second, $queryPrefix): string {
                    fclose($pair[0]);
                    stream_set_timeout($pair[1], 10);
                    $gate = new InstallationQueryGate(static function () use ($pair): void {
                        fwrite($pair[1], "snapshot\n");
                        if ("committed\n" !== fgets($pair[1])) {
                            throw new RuntimeException('test.first_write_not_committed');
                        }
                    }, $queryPrefix);
                    try {
                        return $second($gate);
                    } finally {
                        fclose($pair[1]);
                    }
                },
            ]);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }
}
