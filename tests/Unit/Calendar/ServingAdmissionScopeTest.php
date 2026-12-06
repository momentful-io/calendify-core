<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\Host\ServingAdmissionInterface;
use Calendify\Core\Module\Operations\Http\BeforeServing;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ServingAdmissionScopeTest extends TestCase
{
    /** @return iterable<string,array{?string,string}> */
    public static function unrelatedRoutes(): iterable
    {
        yield 'host page' => ['host_home', '/'];
        yield 'host resource under same URL prefix' => ['host_resource', '/api/v1/unrelated'];
        yield 'unmatched route' => [null, '/missing'];
    }

    #[DataProvider('unrelatedRoutes')]
    public function testUnrelatedHostRoutesDoNotConsultCoreOrBecomeUnavailable(?string $route, string $path): void
    {
        $admission = $this->createMock(ServingAdmissionInterface::class);
        $admission->expects(self::never())->method('check');
        $request = Request::create($path);
        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
        (new BeforeServing($admission, new NullLogger()))->check($event);
        self::assertNull($event->getResponse());
    }

    public function testExplicitUiRouteScopeRetainsFailClosedAdmission(): void
    {
        $admission = $this->createMock(ServingAdmissionInterface::class);
        $admission
            ->expects(self::once())->method('check')->willThrowException(new DomainException('synthetic-unavailable'));
        $request = Request::create('/calendars/synthetic');
        $request->attributes->set('_route', 'ui_calendar');
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
        (new BeforeServing($admission, new NullLogger(), ['calendify_', 'ui_']))->check($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertStringNotContainsString('synthetic-unavailable', (string) $response->getContent());
    }
}
