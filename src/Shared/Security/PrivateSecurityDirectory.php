<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Security;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use SensitiveParameter;

/** Shared canonical private security root; no restored project/cache/log alias is admitted.
 * @internal
 */
final readonly class PrivateSecurityDirectory
{
    private string $directory;

    /** @param list<string> $excludedDirectories */
    public function __construct(#[SensitiveParameter] string $directory, array $excludedDirectories = [])
    {
        $directory = $this->path($directory);
        if ($this->canonical($directory) !== $directory) {
            throw new EnvironmentFailure(
                'security.storage_not_private',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
        $this->separate($directory, $excludedDirectories);
        $this->prepareDirectory($directory);
        $this->directory = $directory;
    }

    private function path(string $directory): string
    {
        $directory = rtrim($directory, '/');
        if (!str_starts_with($directory, '/') || str_contains($directory, "\0") || str_contains($directory, '//')
            || preg_match('~(?:^|/)\.\.?(?:/|$)~', $directory)) {
            throw new InvalidInput(
                'security.invalid_storage_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }

        return $directory;
    }

    /** Resolve an existing ancestor before mkdir so aliases cannot create state inside an excluded tree. */
    private function canonical(string $directory): string
    {
        $ancestor = $directory;
        $parts = [];
        while (!file_exists($ancestor) && !is_link($ancestor)) {
            array_unshift($parts, basename($ancestor));
            $ancestor = \dirname($ancestor);
        }
        $resolved = realpath($ancestor);
        if (false === $resolved) {
            throw new EnvironmentFailure(
                'security.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }

        return [] === $parts ? $resolved : rtrim($resolved, '/') . '/' . implode('/', $parts);
    }

    /** @param list<string> $excludedDirectories */
    private function separate(string $directory, array $excludedDirectories): void
    {
        foreach ($excludedDirectories as $excluded) {
            $excluded = $this->canonical($this->path($excluded));
            if ($directory === $excluded || str_starts_with($directory, $excluded . '/')
                || str_starts_with(
                    $excluded,
                    $directory . '/',
                )) {
                throw new InvalidInput(
                    'security.storage_not_separate',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'security.unavailable',
                );
            }
        }
    }

    private function prepareDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new EnvironmentFailure(
                'security.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
        $permissions = fileperms($directory);
        if (is_link($directory) || false === $permissions || 0 !== ($permissions & 0077) || !is_writable($directory)) {
            throw new EnvironmentFailure(
                'security.storage_not_private',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
    }

    public function value(): string
    {
        return $this->directory;
    }
}
