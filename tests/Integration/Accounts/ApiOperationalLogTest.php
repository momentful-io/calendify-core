<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Host\ServingAdmissionInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Host\OperationalLogger;
use Calendify\Core\Module\Accounts\Http\Security\ApiPrincipal;
use Calendify\Core\Module\Operations\Http\BeforeServing;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\ApiErrors;
use Calendify\Core\Shared\Http\ApiResponse;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\Problems;
use Calendify\Core\Shared\Log\OperationalRecords;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[Group('local-integration')]
final class ApiOperationalLogTest extends TestCase
{
    /** @return iterable<string,array{bool}> */
    public static function identities(): iterable
    {
        yield 'current principal' => [true];
        yield 'fallback request attribution' => [false];
    }

    public function testMutationAcknowledgementsReturnAggregateValidatorsWithoutReadNotModifiedHandling(): void
    {
        $tag = EntityTags::tag(new PublicationRevision(Identity::create(), '2', ['relation.time_order_changed']));
        foreach (['PATCH', 'PUT', 'POST', 'DELETE'] as $method) {
            foreach ([200, 422] as $status) {
                $request = Request::create('/api/v1/entries/invented', $method);
                $request->attributes->set('_api_resource_class', CollectionResource::class);
                $request->headers->set('If-None-Match', $tag);
                $request->attributes->set('_calendify_write_etag', $tag);
                $requests = new RequestStack();
                $requests->push($request);
                $context = new ApiContext(
                    requests: $requests,
                    tokens: new TokenStorage(),
                    enabled: true,
                    urls: new UrlGenerator(new RouteCollection(), new RequestContext()),
                );
                $response = new Response('Synthetic acknowledgement', $status);
                (new ApiResponse($context, new NullLogger()))->finish(
                    new ResponseEvent(
                        $this->createStub(HttpKernelInterface::class),
                        $request,
                        HttpKernelInterface::MAIN_REQUEST,
                        $response,
                    ),
                );
                self::assertSame($status, $response->getStatusCode());
                self::assertSame($status < 400 ? $tag : null, $response->getEtag());
                self::assertFalse($response->headers->has('Last-Modified'));
                self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            }
        }
    }

    #[DataProvider('identities')]
    public function testOperationalOutputKeepsOnlyCurrentActorUuidWithoutResourceAddressCredentialOrPayload(
        bool $authenticated,
    ): void {
        $identity = Identity::create();
        $resource = Identity::create();
        $private = [
            'synthetic-secret-password',
            'synthetic-private-query-token',
            'synthetic-private-response',
            'synthetic-bearer',
            (string) $resource,
        ];
        $request = Request::create(
            '/api/v1/accounts/' . $identity . '/profile?token=' . $private[1],
            'POST',
            server: ['REMOTE_ADDR' => '192.0.2.33', 'HTTP_AUTHORIZATION' => 'Bearer ' . $private[3]],
            content: $private[0],
        );
        $request->attributes->set('_api_resource_class', CollectionResource::class);
        $request->attributes->add([
            '_route' => '_api_/accounts/{id}/profile_post',
            'id' => (string) $identity,
            '_calendify_resource' => (string) $resource,
            '_calendify_authenticated_actor' => (string) $identity,
            '_calendify_correlation' => str_repeat('a', 32),
            '_calendify_start' => hrtime(true),
        ]);
        $requests = new RequestStack();
        $requests->push($request);
        $tokens = new TokenStorage();
        if ($authenticated) {
            $tokens->setToken(
                new UsernamePasswordToken(
                    new ApiPrincipal(new AuthenticatedAccount($identity, '1')),
                    'api',
                    ['ROLE_CORE_CLIENT'],
                ),
            );
        }
        $context = new ApiContext(
            requests: $requests, tokens: $tokens, enabled: true, urls: new UrlGenerator(
                new RouteCollection(), new RequestContext(),
            ),
        );
        $logger = new class extends AbstractLogger {
            /** @var list<array{message:string,context:array<string,mixed>}> */
            public array $records = [];

            /** @param array<string,mixed> $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['message' => (string) $message, 'context' => $context];
            }
        };
        (new ApiResponse($context, $logger))->finish(
            new ResponseEvent(
                $this->createStub(HttpKernelInterface::class),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                new Response($private[2]),
            ),
        );
        self::assertCount(1, $logger->records);
        $encoded = json_encode($logger->records, \JSON_THROW_ON_ERROR);
        foreach ([...$private, '192.0.2.33', '/profile?token='] as $sentinel) {
            self::assertStringNotContainsString($sentinel, $encoded);
        }
        self::assertSame(['actor', 'route', 'method', 'status', 'correlation', 'elapsed_ms'],
            array_keys($logger->records[0]['context']));
        self::assertSame($authenticated ? (string) $identity : null, $logger->records[0]['context']['actor']);
        if (!$authenticated) {
            self::assertStringNotContainsString((string) $identity, $encoded);
        }
        self::assertSame(str_repeat('a', 32), $logger->records[0]['context']['correlation']);
        self::assertSame(200, $logger->records[0]['context']['status']);
    }

    public function testServingRefusalAndApiFailureReachTheDefaultSanitizedOperatorLog(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'calendify-default-log-');
        self::assertIsString($path);
        $previousLog = ini_get('error_log');
        self::assertIsString($previousLog);
        self::assertNotFalse(ini_set('error_log', $path));
        $envVerbosity = $_ENV['SHELL_VERBOSITY'] ?? null;
        $serverVerbosity = $_SERVER['SHELL_VERBOSITY'] ?? null;
        unset($_ENV['SHELL_VERBOSITY'], $_SERVER['SHELL_VERBOSITY']);
        try {
            $logger = new OperationalLogger(new Logger());
            $kernel = $this->createStub(HttpKernelInterface::class);
            $resource = (string) Identity::create();
            $uri = '/api/v1/entries/' . $resource . '?q=invented-private-query';
            $request = Request::create($uri, server: [
                'HTTP_AUTHORIZATION' => 'Bearer invented-private-credential',
                'REMOTE_ADDR' => '192.0.2.33',
            ]);
            $request->attributes->set('_api_resource_class', CollectionResource::class);
            $request->attributes->set('_route', 'calendify_entry_read');
            $admission = $this->createStub(ServingAdmissionInterface::class);
            $admission->method('check')->willThrowException(new DomainException('invented-private-diagnostic'));
            $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
            (new BeforeServing($admission, $logger))->check($event);
            $response = $event->getResponse();
            self::assertNotNull($response);
            self::assertSame(503, $response->getStatusCode());
            $correlation = $response->headers->get('X-Correlation-ID');
            self::assertIsString($correlation);
            self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/D', $correlation);
            $requests = new RequestStack();
            $requests->push($request);
            $context = new ApiContext(
                requests: $requests,
                tokens: new TokenStorage(),
                enabled: true,
                urls: new UrlGenerator(new RouteCollection(), new RequestContext()),
            );
            // Admission owns its refusal record; the response subscriber must not duplicate it.
            (new ApiResponse($context, $logger))->finish(
                new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response),
            );
            $requests->pop();
            $apiRequest = Request::create($uri);
            $apiRequest->attributes->set('_api_resource_class', EntryResource::class);
            $apiRequest->attributes->add(
                [
                    '_route' => 'calendify_entry_read',
                    '_calendify_correlation' => str_repeat('a', 32),
                    '_calendify_start' => hrtime(true),
                ],
            );
            $requests->push($apiRequest);
            $subscriber = new ApiResponse($context, $logger);
            $subscriber->finish(
                new ResponseEvent(
                    $kernel,
                    $apiRequest,
                    HttpKernelInterface::MAIN_REQUEST,
                    new Response('invented-private-success'),
                ),
            );
            $failureEvent = new ExceptionEvent(
                $kernel,
                $apiRequest,
                HttpKernelInterface::MAIN_REQUEST,
                new OperationFailed(
                    'evaluation.concurrent_change',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                ),
            );
            (new ApiErrors($context, new Problems()))->respond($failureEvent);
            $failureResponse = $failureEvent->getResponse();
            self::assertNotNull($failureResponse);
            $subscriber->finish(
                new ResponseEvent($kernel, $apiRequest, HttpKernelInterface::MAIN_REQUEST, $failureResponse),
            );
            $input = file_get_contents($path);
            self::assertIsString($input);
            $records = OperationalRecords::errors($input, 10);
            self::assertCount(2, $records['items']);
            $byEvent = array_column($records['items'], null, 'event');
            self::assertSame(DomainException::class, $byEvent['installation.serving_refused']['failureClass']);
            self::assertSame($correlation, $byEvent['installation.serving_refused']['correlation']);
            self::assertSame(str_repeat('a', 32), $byEvent['calendify.api.request']['correlation']);
            foreach ($records['items'] as $record) {
                self::assertSame('error', $record['level']);
                self::assertSame(503, $record['status']);
            }
            foreach (['invented-private', $resource, '192.0.2.33', 'status=200', 'calendify_entry_read'] as $private) {
                self::assertStringNotContainsString($private, $input);
            }
        } finally {
            ini_set('error_log', $previousLog);
            if (null !== $envVerbosity) {
                $_ENV['SHELL_VERBOSITY'] = $envVerbosity;
            }
            if (null !== $serverVerbosity) {
                $_SERVER['SHELL_VERBOSITY'] = $serverVerbosity;
            }
            unlink($path);
        }
    }
}
