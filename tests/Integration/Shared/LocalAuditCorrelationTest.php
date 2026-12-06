<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\ApiRequest;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Persistence\Connection\RequestAudit;
use Calendify\Core\Shared\Security\SecurityLimits;
use Doctrine\DBAL\DriverManager;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

#[Group('local-integration')]
final class LocalAuditCorrelationTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function invalidIds(): iterable
    {
        yield 'empty' => [''];
        yield 'short' => [str_repeat('a', 31)];
        yield 'long' => [str_repeat('a', 33)];
        yield 'uppercase' => [str_repeat('A', 32)];
        yield 'nonhex' => [str_repeat('g', 32)];
        yield 'newline' => [str_repeat('a', 31) . "\n"];
    }

    public function testLibraryScopesNestRestoreAfterFailuresAndStayOnTheirOwnConnectionWithoutSql(): void
    {
        $first = $this->connection();
        $other = $this->connection();
        $first->setAuditCorrelation(str_repeat('a', 32));
        $result = $first->withAuditCorrelation(str_repeat('b', 32), function () use ($first, $other): string {
            self::assertSame(str_repeat('b', 32), $first->auditCorrelation());
            self::assertNull($other->auditCorrelation());
            try {
                $first->withAuditCorrelation(str_repeat('c', 32), static function (): never {
                    throw new DomainException('synthetic.expected');
                });
            } catch (DomainException $failure) {
                self::assertSame('synthetic.expected', $failure->getMessage());
            }
            self::assertSame(str_repeat('b', 32), $first->auditCorrelation());

            return 'result';
        });
        self::assertSame('result', $result);
        self::assertSame(str_repeat('a', 32), $first->auditCorrelation());
        $first->setAuditCorrelation(null);
        self::assertNull($first->auditCorrelation());
        self::assertFalse($first->isConnected());
        self::assertFalse($other->isConnected());
    }

    private function connection(): ReaderConnection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql', 'wrapperClass' => ReaderConnection::class],
        );
        self::assertInstanceOf(ReaderConnection::class, $connection);

        return $connection;
    }

    #[DataProvider('invalidIds')]
    public function testInvalidMetadataCannotReplaceAnExistingScope(string $id): void
    {
        $connection = $this->connection();
        $connection->setAuditCorrelation(str_repeat('a', 32));
        try {
            $connection->setAuditCorrelation($id);
            self::fail('Only a fixed safe opaque correlation ID is accepted.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('audit.invalid_correlation', $failure->getMessage());
        }
        self::assertSame(str_repeat('a', 32), $connection->auditCorrelation());
        self::assertFalse($connection->isConnected());
    }

    public function testRealKernelRestoresScopeAfterSuccessHandledErrorBadBodyAndUncaughtFailure(): void
    {
        $connection = $this->connection();
        $outer = str_repeat('a', 32);
        $connection->setAuditCorrelation($outer);
        $kernel = $this->kernel($connection);
        $seen = [];
        foreach (['success', 'handled', 'bad-body', 'uncaught'] as $mode) {
            $request = Request::create(
                '/api/v1/example',
                'bad-body' === $mode ? 'POST' : 'GET',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: 'bad-body' === $mode ? '{' : null,
            );
            $request->attributes->set('_api_resource_class', EntryResource::class);
            $request->headers->set('X-Correlation-ID', 'synthetic-untrusted@example.invalid');
            $request->attributes->set('_controller', function () use ($connection, $outer, $mode): Response {
                self::assertNotNull($connection->auditCorrelation());
                self::assertNotSame($outer, $connection->auditCorrelation());
                if ('success' !== $mode) {
                    throw new DomainException('synthetic.expected');
                }

                return new Response('ok');
            });
            try {
                $response = $kernel->handle($request, catch: 'uncaught' !== $mode);
                self::assertSame('success' === $mode ? 200 : 500, $response->getStatusCode());
            } catch (DomainException $failure) {
                self::assertSame('uncaught', $mode);
                self::assertSame('synthetic.expected', $failure->getMessage());
            }
            $id = $request->attributes->get('_calendify_correlation');
            self::assertIsString($id);
            self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $id);
            $seen[] = $id;
            self::assertSame($outer, $connection->auditCorrelation());
            self::assertFalse($request->attributes->has('_calendify_previous_audit_correlation'));
        }
        self::assertCount(4, array_unique($seen));
        self::assertFalse($connection->isConnected());
    }

    private function kernel(ReaderConnection $connection): HttpKernel
    {
        $requests = new RequestStack();
        $context = new ApiContext(
            requests: $requests,
            tokens: new TokenStorage(),
            enabled: true,
            urls: $this->createStub(UrlGeneratorInterface::class),
        );
        $limits = new SecurityLimits(
            sys_get_temp_dir() . '/calendify-correlation-' . bin2hex(random_bytes(12)),
            str_repeat('synthetic-key', 4),
        );
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ApiRequest($context, $limits, new RequestAudit($connection)));
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event): void {
            $event->setResponse(new Response('', 500));
        });

        return new HttpKernel($dispatcher, new ControllerResolver(), $requests);
    }

    public function testSubrequestsKeepMainScopeAndUnrelatedNativeRequestsPreserveHostContext(): void
    {
        $connection = $this->connection();
        $outer = str_repeat('a', 32);
        $connection->setAuditCorrelation($outer);
        $kernel = $this->kernel($connection);
        $main = Request::create('/api/v1/outer');
        $main->attributes->set('_api_resource_class', EntryResource::class);
        $main->attributes->set('_controller', function () use ($connection, $kernel): Response {
            $id = $connection->auditCorrelation();
            $inner = Request::create('/api/v1/inner');
            $inner->attributes->set('_controller', function () use ($connection, $id): Response {
                self::assertSame($id, $connection->auditCorrelation());

                return new Response('inner');
            });
            self::assertSame('inner', $kernel->handle($inner, HttpKernel::SUB_REQUEST)->getContent());
            self::assertSame($id, $connection->auditCorrelation());
            self::assertFalse($inner->attributes->has('_calendify_previous_audit_correlation'));

            return new Response('main');
        });
        self::assertSame('main', $kernel->handle($main)->getContent());
        self::assertSame($outer, $connection->auditCorrelation());
        $native = Request::create('/account');
        $native->attributes->set('_controller', function () use ($connection, $outer): Response {
            self::assertSame($outer, $connection->auditCorrelation());

            return new Response('native');
        });
        self::assertSame('native', $kernel->handle($native)->getContent());
        self::assertSame($outer, $connection->auditCorrelation());
        self::assertFalse($connection->isConnected());
    }
}
