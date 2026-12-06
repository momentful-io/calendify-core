<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Host;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** One canonical protected host namespace, shared by the handler and erasure index. */
final readonly class SessionDirectory
{
    public string $path;

    public function __construct(
        string $directory,
        string $projectDirectory,
        string $securityDirectory,
        ?string $cacheDirectory = null,
        ?string $logDirectory = null,
    ) {
        $directory = $this->canonical($directory);
        $excluded = [$projectDirectory, $securityDirectory];
        foreach ([$cacheDirectory, $logDirectory] as $path) {
            if (null !== $path) {
                $excluded[] = $path;
            }
        }
        $this->separate($directory, $excluded);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new EnvironmentFailure(
                'session.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
        self::requirePrivate($directory);
        $this->path = $directory;
    }

    private function canonical(string $path): string
    {
        $path = rtrim($path, '/');
        $this->syntax($path);
        $current = $path;
        $parts = [];
        while (!file_exists($current) && !is_link($current)) {
            $parts[] = basename($current);
            $current = \dirname($current);
        }
        $resolved = realpath($current);
        if (false === $resolved || $resolved !== $current || is_link($current)) {
            throw new EnvironmentFailure(
                'session.storage_not_private',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
        $canonical = [] === $parts ? $resolved : rtrim($resolved, '/') . '/' . implode('/', array_reverse($parts));
        if ($canonical !== $path) {
            throw new EnvironmentFailure(
                'session.storage_not_private',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }

        return $canonical;
    }

    private function syntax(string $path): void
    {
        if (!str_starts_with($path, '/') || preg_match('~[;\x00]|(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            throw new InvalidInput(
                'session.invalid_directory',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
    }

    /** @param list<string> $excluded */
    private function separate(string $directory, array $excluded): void
    {
        foreach ($excluded as $path) {
            $other = $this->canonical($path);
            if ($directory === $other || str_starts_with($directory, $other . '/')
                || str_starts_with(
                    $other,
                    $directory . '/',
                )) {
                throw new InvalidInput(
                    'session.storage_not_separate',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'security.unavailable',
                );
            }
        }
    }

    public static function requirePrivate(string $directory): void
    {
        clearstatcache(true, $directory);
        $mode = @fileperms($directory);
        if (realpath($directory) !== $directory || is_link($directory) || false === $mode || 0 !== ($mode & 0077)
            || !is_dir($directory)
            || !is_writable($directory)) {
            throw new EnvironmentFailure(
                'session.storage_not_private',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
    }
}
