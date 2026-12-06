<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Shared\ProductMetadata;
use Closure;
use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;

final class ProductMetadataTest extends TestCase
{
    public function testUnknownRootComposerVersionUsesTheProductReleaseFallback(): void
    {
        $this->withComposerVersion('1.0.0+no-version-set', static function (): void {
            self::assertSame('0.0.1', ProductMetadata::version());
            self::assertSame('-//Calendify//Core 0.0.1//EN', ProductMetadata::calendarProductId());
            self::assertSame('Calendify-Core/0.0.1 social-login', ProductMetadata::userAgent());
        });
    }

    private function withComposerVersion(string $version, Closure $check): void
    {
        $vendor = sys_get_temp_dir() . '/calendify-composer-version-' . bin2hex(random_bytes(8));
        mkdir($vendor . '/composer', 0700, true);
        $package = [
            'name' => 'calendify/core',
            'pretty_version' => $version,
            'version' => '1.0.0.0',
            'dev_requirement' => false,
        ];
        file_put_contents(
            $vendor . '/composer/installed.php',
            '<?php return ' . var_export(['root' => $package, 'versions' => ['calendify/core' => $package]], true) . ';',
        );
        $loader = new ClassLoader($vendor);
        $loader->register(true);
        try {
            $check();
        } finally {
            $loader->unregister();
            unlink($vendor . '/composer/installed.php');
            rmdir($vendor . '/composer');
            rmdir($vendor);
        }
    }

    public function testAnExplicitInstalledPackageVersionRetainsItsIdentity(): void
    {
        $this->withComposerVersion('v2.3.4', static function (): void {
            self::assertSame('2.3.4', ProductMetadata::version());
        });
    }
}
