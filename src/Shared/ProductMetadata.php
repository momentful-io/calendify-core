<?php

declare(strict_types=1);

namespace Calendify\Core\Shared;

use Composer\InstalledVersions;

/** Product identity and release fallback for standalone source builds. @internal */
final class ProductMetadata
{
    public static function calendarProductId(): string
    {
        return '-//' . str_replace(' ', '//', self::name()) . ' ' . self::version() . '//EN';
    }

    public static function name(): string
    {
        return self::build()['name'];
    }

    /** @return array{name:string,version:string} */
    private static function build(): array
    {
        return json_decode(
            (string) file_get_contents(\dirname(__DIR__, 2) . '/resources/product.json'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
    }

    public static function version(): string
    {
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('calendify/core')) {
            $version = InstalledVersions::getPrettyVersion('calendify/core');
            if (null !== $version && !str_contains($version, '+no-version-set')
                && preg_match(
                    '/\Av?[0-9]+\.[0-9]+\.[0-9]+(?:[-+].*)?\z/',
                    $version,
                )) {
                return ltrim($version, 'v');
            }
        }

        return self::build()['version'];
    }

    public static function userAgent(): string
    {
        return str_replace(' ', '-', self::name()) . '/' . self::version() . ' social-login';
    }
}
