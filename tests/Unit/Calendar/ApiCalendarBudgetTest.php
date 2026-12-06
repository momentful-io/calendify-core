<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use ApiPlatform\Metadata\Get;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\Serializer\XmlOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\State\CollectionOccurrencesProvider;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\ApiErrors;
use Calendify\Core\Shared\Http\Problems;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class ApiCalendarBudgetTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function retryableReadFailures(): iterable
    {
        yield 'returned native deadline' => ['evaluation.incomplete'];
        yield 'source changed' => ['evaluation.context_changed'];
        yield 'concurrent change' => ['evaluation.concurrent_change'];
    }

    public function testDisabledReaderHasAnExplicitUnavailableProblem(): void
    {
        $request = Request::create('/api/v1/collections/00000000-0000-4000-8000-000000000001/occurrences');
        $request->attributes->set('_api_resource_class', CollectionResource::class);
        $stack = new RequestStack();
        $stack->push($request);
        $context = new ApiContext(
            requests: $stack, tokens: new TokenStorage(), enabled: true, urls: new UrlGenerator(
                new RouteCollection(), new RequestContext(),
            ),
        );
        try {
            (new CollectionOccurrencesProvider(
                $context,
                new MockClock('2026-10-27T12:00:00+00:00'),
                new OccurrenceResponses($context, new JsonOccurrencePageEncoder(), new XmlOccurrencePageEncoder()),
            ))->provide(new Get());
            self::fail('No disabled reader can produce an empty success page.');
        } catch (HttpException $failure) {
            $event = new ExceptionEvent(
                $this->createStub(HttpKernelInterface::class),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                $failure,
            );
            (new ApiErrors($context, new Problems()))->respond($event);
            $response = $event->getResponse();
            self::assertNotNull($response);
            self::assertSame(503, $response->getStatusCode());
            $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('capability.unavailable', $body['code']);
            self::assertArrayNotHasKey('items', $body);
        }
    }

    #[DataProvider('retryableReadFailures')]
    public function testCurrentReadFailureIsARetryableProblemWithoutAPartialPage(string $failure): void
    {
        $request = Request::create('/api/v1/collections/00000000-0000-4000-8000-000000000001/occurrences');
        $request->attributes->set('_api_resource_class', CollectionResource::class);
        $stack = new RequestStack();
        $stack->push($request);
        $context = new ApiContext(
            requests: $stack, tokens: new TokenStorage(), enabled: true, urls: new UrlGenerator(
                new RouteCollection(), new RequestContext(),
            ),
        );
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new OperationFailed($failure, failureKind: FailureKind::Incomplete, failureCode: 'evaluation.incomplete'),
        );
        (new ApiErrors($context, new Problems()))->respond($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('1', $response->headers->get('Retry-After'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control') ?? '');
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('evaluation.incomplete', $body['code']);
        self::assertSame(503, $body['status']);
        self::assertArrayNotHasKey('items', $body);
        self::assertArrayNotHasKey('nextCursor', $body);
    }

    public function testConcurrentReadChangeReturnsRetryableIncompleteWithoutAConflictOrPage(): void
    {
        $request = Request::create('/api/v1/collections/00000000-0000-4000-8000-000000000001/occurrences');
        $request->attributes->set('_api_resource_class', CollectionResource::class);
        $stack = new RequestStack();
        $stack->push($request);
        $context = new ApiContext(
            requests: $stack, tokens: new TokenStorage(), enabled: true, urls: new UrlGenerator(
                new RouteCollection(), new RequestContext(),
            ),
        );
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new OperationFailed(
                'evaluation.concurrent_change',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            ),
        );
        (new ApiErrors($context, new Problems()))->respond($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('1', $response->headers->get('Retry-After'));
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('evaluation.incomplete', $body['code']);
        self::assertArrayNotHasKey('items', $body);
        self::assertArrayNotHasKey('nextCursor', $body);
    }
}
