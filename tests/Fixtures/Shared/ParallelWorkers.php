<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Closure;
use RuntimeException;
use Throwable;

/** Local processes begin together; caller closes SQL before fork and reconnects afterwards. */
final class ParallelWorkers
{
    /**
     * @param list<Closure(): string> $workers
     *
     * @return list<string>
     */
    public static function run(array $workers): array
    {
        $children = [];
        try {
            foreach ($workers as $work) {
                $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
                if (false === $pair) {
                    throw new RuntimeException('test.socket_failed');
                }
                $process = pcntl_fork();
                if (-1 === $process) {
                    throw new RuntimeException('test.fork_failed');
                }
                if (0 === $process) {
                    fclose($pair[0]);
                    fgets($pair[1]);
                    try {
                        fwrite($pair[1], json_encode(['result' => $work()], \JSON_THROW_ON_ERROR) . "\n");
                        exit(0);
                    } catch (Throwable $failure) {
                        fwrite(
                            $pair[1],
                            json_encode(['error' => $failure::class, 'code' => $failure->getMessage()],
                                \JSON_THROW_ON_ERROR) . "\n",
                        );
                        exit(1);
                    }
                }
                fclose($pair[1]);
                $children[] = [$process, $pair[0]];
            }
            foreach ($children as [$process, $pipe]) {
                stream_set_timeout($pipe, 20);
                fwrite($pipe, "go\n");
            }
            $results = [];
            foreach ($children as [$process, $pipe]) {
                $line = fgets($pipe);
                fclose($pipe);
                if (false === $line) {
                    posix_kill($process, \SIGTERM);
                    pcntl_waitpid($process, $status);
                    throw new RuntimeException('test.worker_timeout');
                }
                pcntl_waitpid($process, $status);
                $result = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
                if (!\is_array($result) || !isset($result['result']) || !\is_string($result['result'])
                    || 0 !== pcntl_wexitstatus($status)) {
                    throw new RuntimeException('test.worker_failed:' . $line);
                }
                $results[] = $result['result'];
            }

            return $results;
        } finally {
            foreach ($children as [$process, $pipe]) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
                if (0 === pcntl_waitpid($process, $status, WNOHANG)) {
                    posix_kill($process, SIGTERM);
                    pcntl_waitpid($process, $status);
                }
            }
        }
    }
}
