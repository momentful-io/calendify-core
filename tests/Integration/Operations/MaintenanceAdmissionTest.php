<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\LibraryKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class MaintenanceAdmissionTest extends TestCase
{
    public function testExplicitMaintenanceRefusesOwnedRouteBeforeSessionsWithoutErasureReplayCommands(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $scenario = new PublicationScenario();
        $root = sys_get_temp_dir() . '/calendify-test-maintenance-' . bin2hex(random_bytes(8));
        mkdir($root . '/project', 0700, true);
        $kernel = new LibraryKernel(
            $root,
            databaseUrl: 'mysql://root@127.0.0.1:3306/calendify_test_' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
            servingProbe: true,
        );
        try {
            $scenario->connection->executeStatement('UPDATE core_installation SET maintenance=1 WHERE id=1');
            $kernel->boot();
            $application = new Application($kernel);
            self::assertFalse($application->has('calendify:erasure-journal'));
            self::assertFalse($application->has('calendify:erasure-recovery'));
            $unrelated = Request::create('https://calendify.invalid/synthetic-missing-page');
            $unrelatedResponse = $kernel->handle($unrelated);
            self::assertSame(404, $unrelatedResponse->getStatusCode());
            self::assertFalse($unrelatedResponse->headers->has('X-Correlation-ID'));
            self::assertFalse($unrelated->hasSession());
            $kernel->terminate($unrelated, $unrelatedResponse);
            $request = Request::create('https://calendify.invalid/synthetic-core-serving');
            $response = $kernel->handle($request);
            self::assertSame(503, $response->getStatusCode());
            $body = $response->getContent();
            self::assertIsString($body);
            self::assertSame('installation.unavailable', json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['code']);
            self::assertStringNotContainsString('installation.incompatible_or_maintenance', $body);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertFalse($request->hasSession());
            self::assertSame([], $response->headers->getCookies());
            self::assertMatchesRegularExpression(
                '/\A[a-f0-9]{32}\z/',
                $response->headers->get('X-Correlation-ID') ?? '',
            );
            $kernel->terminate($request, $response);
        } finally {
            $kernel->shutdown();
            $scenario->connection->close();
            (new Filesystem())->remove($root);
        }
    }
}
