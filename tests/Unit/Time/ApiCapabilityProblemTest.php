<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use ApiPlatform\Metadata\Get;
use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Exception\ExportLimitExceeded;
use Calendify\Core\Module\Accounts\Authentication\AccessJwt;
use Calendify\Core\Module\Catalogue\Http\State\ProgrammeOutlineProvider;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\ApiErrors;
use Calendify\Core\Shared\Http\Problems;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Throwable;

final class ApiCapabilityProblemTest extends TestCase
{
    /** @return iterable<string,array{bool}> */
    public static function invalidJwtConfigurations(): iterable
    {
        yield 'trusted key material' => [true];
        yield 'trusted issuer policy' => [false];
    }

    /** @return iterable<string,array{string}> */
    public static function formats(): iterable
    {
        yield 'JSON' => ['application/json'];
        yield 'XML request still receives a problem' => ['application/xml'];
    }

    /** @return iterable<string,array{string,string,bool}> */
    public static function serviceFailures(): iterable
    {
        foreach (
            [
                'type.unavailable',
                'time.provider_schema_missing',
                'time.incompatible_provider',
                'time.fixed_reader_unavailable',
                'time.fixed_reader_unsupported',
                'time.run_capability_unavailable',
                'time.exception_capability_unavailable',
                'time.search_capability_unavailable',
                'type.query_capability_unavailable',
                'type.query_schema_unavailable',
                'time.fixed_anchor_offset_unsupported',
            ] as $code
        ) {
            yield $code => [$code, 'capability.unavailable', false];
        }
        yield 'time data maintenance required' => ['time.data_upgrade_required', 'installation.unavailable', false];
        yield 'time data could not be loaded' => ['time.data_version_unavailable', 'installation.unavailable', true];
    }

    /** @return iterable<string,array{string,string,int,string}> */
    public static function otherFailures(): iterable
    {
        yield 'invalid bounds' => ['validation', 'time.invalid_bounds', 422, 'request.invalid'];
        yield 'validation with similar text' => ['validation', 'time.provider_unavailable', 422, 'request.invalid'];
        yield 'context timezone input' => [
            'domain',
            'time.context_timezone_required',
            422,
            'time.context_timezone_required',
        ];
        yield 'ambiguous context input' => ['domain', 'time.context_ambiguous', 422, 'time.context_ambiguous'];
        yield 'unknown temporal refusal' => ['domain', 'time.future_rule_refusal', 409, 'operation.refused'];
        yield 'source changed' => ['domain', 'time.data_changed_during_resolution', 409, 'operation.refused'];
        yield 'current account invalid' => ['domain', 'authentication.no_longer_valid', 401, 'authentication.invalid'];
        yield 'supplied assertion invalid' => ['domain', 'authentication.invalid', 401, 'authentication.invalid'];
        yield 'unrecognized runtime key text' => ['runtime', 'jwt.invalid_keys', 500, 'internal.error'];
        yield 'hidden resource' => ['domain', 'resource.not_found', 404, 'resource.not_found'];
        yield 'stale write' => ['domain', 'write.precondition_failed', 412, 'write.precondition_failed'];
        yield 'unrecognized runtime problem' => ['runtime', 'time.provider_unavailable', 500, 'internal.error'];
    }

    public function testUnknownInputDetailHasReadableFallbackAndOnlySafeParameterNames(): void
    {
        $response = $this->respond(
            new InvalidInput(
                'Private submitted value and SQL must never appear', detailCode: 'example.future_detail',
                fields: ['dateFrom', 'dateUntil', 'dateFrom', 'private@example.test', 'private submitted value'],
            ),
            'application/json',
        );
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('request.invalid', $body['code']);
        self::assertSame(['dateFrom', 'dateUntil'], $body['fields']);
        self::assertStringContainsString('supplied values are invalid', $body['detail']);
        foreach (
            [
                'Private submitted',
                'SQL',
                'example.future_detail',
                'private@example.test',
                'private submitted value',
            ] as $private
        ) {
            self::assertStringNotContainsString($private, (string) $response->getContent());
        }
    }

    private function respond(Throwable $failure, string $accept): Response
    {
        $request = Request::create('/api/v1/collections/00000000-0000-4000-8000-000000000001/occurrences');
        $request->attributes->set('_api_resource_class', CollectionResource::class);
        $request->headers->set('Accept', $accept);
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
            $failure,
        );
        (new ApiErrors($context, new Problems()))->respond($event);
        $response = $event->getResponse();
        self::assertNotNull($response);

        return $response;
    }

    public function testExportRefusalsNameTheNarrowingOptionWithoutReturningAPartialFile(): void
    {
        foreach (['application/json', 'application/xml'] as $accept) {
            $response = $this->respond(new ExportLimitExceeded(1500), $accept);
            $this->assertProblem($response, 422, 'export.limit_exceeded');
            self::assertStringContainsString('1500', (string) $response->getContent());
            $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertStringContainsString('dateFrom/dateUntil', $body['detail']);
            $this->assertProblem(
                $this->respond(
                    new OperationFailed(
                        'private diagnostic',
                        failureKind: FailureKind::InvalidInput,
                        failureCode: 'export.scope_bounds_required',
                    ),
                    $accept,
                ),
                422,
                'export.scope_bounds_required',
            );
        }
    }

    private function assertProblem(Response $response, int $status, string $code): void
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control') ?? '');
        self::assertFalse($response->headers->has('ETag'));
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['type', 'title', 'status', 'code', 'correlationId', 'detail'], array_keys($body));
        self::assertIsString($body['detail']);
        self::assertNotSame('', $body['detail']);
        self::assertSame($status, $body['status']);
        self::assertSame($code, $body['code']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $body['correlationId']);
    }

    #[DataProvider('formats')]
    public function testDisabledInstallationFunctionReturnsUnavailableAcrossFormats(string $accept): void
    {
        $this->assertProblem(
            $this->respond(
                new OperationFailed(
                    'private diagnostic',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                ),
                $accept,
            ),
            503,
            'capability.unavailable',
        );
    }

    #[DataProvider('formats')]
    public function testMissingInstalledProviderReturnsAnUnavailableProblem(string $accept): void
    {
        try {
            (new RuleRegistry([]))->require('example.disabled');
            self::fail('A missing provider cannot produce a complete page.');
        } catch (DomainException $failure) {
            $this->assertProblem($this->respond($failure, $accept), 503, 'capability.unavailable');
        }
    }

    #[DataProvider('serviceFailures')]
    public function testKnownCapabilitiesAndInstallationFailuresAreUnavailable(
        string $internal,
        string $public,
        bool $runtime,
    ): void {
        $failure = $runtime ? new EnvironmentFailure(
            $internal,
            failureKind: FailureKind::Unavailable,
            failureCode: $public,
        ) : new OperationFailed($internal, failureKind: FailureKind::Unavailable, failureCode: $public);
        $response = $this->respond($failure, 'application/json');
        $this->assertProblem($response, 503, $public);
        self::assertStringNotContainsString($internal, (string) $response->getContent());
    }

    #[DataProvider('otherFailures')]
    public function testTemporalPrefixDoesNotHideValidationAuthenticationOrConflicts(
        string $kind,
        string $message,
        int $status,
        string $code,
    ): void {
        $failureKind = match ($status) {
            401 => FailureKind::Authentication,
            404 => FailureKind::NotFound,
            412 => FailureKind::Precondition,
            422 => FailureKind::InvalidInput,
            409 => FailureKind::Conflict,
            default => FailureKind::Internal,
        };
        $failure = match ($kind) {
            'validation' => new InvalidInput($message, failureKind: $failureKind, failureCode: $code),
            'runtime' => new EnvironmentFailure($message, failureKind: $failureKind, failureCode: $code),
            default => new OperationFailed($message, failureKind: $failureKind, failureCode: $code),
        };
        $this->assertProblem($this->respond($failure, 'application/json'), $status, $code);
    }

    public function testDisabledProgrammeReaderRemainsAnOptionalApiCapability(): void
    {
        $context = new ApiContext(
            requests: new RequestStack(),
            tokens: new TokenStorage(),
            enabled: true,
            urls: new UrlGenerator(new RouteCollection(), new RequestContext()),
        );
        try {
            (new ProgrammeOutlineProvider($context))->provide(new Get());
            self::fail('An unconfigured reader must not produce a page.');
        } catch (HttpException $failure) {
            self::assertSame(503, $failure->getStatusCode());
            self::assertSame('capability.unavailable', $failure->getMessage());
        }
    }

    public function testHumanOnlyPersonalFilterRefusalIsAnAuthorizationProblem(): void
    {
        $failure = new AuthorizationDenied(
            null,
            'selection.interactive',
            publicCode: 'selection.interactive_owner_required',
        );
        $this->assertProblem($this->respond($failure, 'application/json'), 403, 'access.denied');
    }

    public function testAnonymousPersonalFilterRequiresAuthenticationInBothRepresentations(): void
    {
        $failure = (new AuthorizationDenied(
            null,
            'catalogue.personal',
            publicCode: 'catalogue.personal_authentication_required',
        ))->forFields(['owner']);
        foreach (['application/json', 'application/xml'] as $accept) {
            $this->assertProblem($this->respond($failure, $accept), 401, 'authentication.required');
        }
    }

    public function testEventRelationFieldErrorsAndUnavailableStoredContractsKeepTheirSafeProblemSemantics(): void
    {
        foreach (['application/json', 'application/xml'] as $accept) {
            foreach (['relation.later_start_required', 'relation.single_absolute_start_required'] as $code) {
                $this->assertProblem(
                    $this->respond(
                        new OperationFailed($code, failureKind: FailureKind::InvalidInput, failureCode: $code),
                        $accept,
                    ),
                    422,
                    $code,
                );
            }
            foreach (['relation.settings_unavailable', 'relation.selection_limit'] as $code) {
                $response = $this->respond(
                    new OperationFailed(
                        $code,
                        failureKind: FailureKind::Unavailable,
                        failureCode: 'capability.unavailable',
                    ),
                    $accept,
                );
                $this->assertProblem($response, 503, 'capability.unavailable');
                self::assertStringNotContainsString($code, (string) $response->getContent());
            }
        }
    }

    #[DataProvider('invalidJwtConfigurations')]
    public function testTrustedJwtConfigurationFailureIsUnavailable(bool $invalidKeys): void
    {
        $pair = sodium_crypto_sign_keypair();
        try {
            new AccessJwt(
                new MockClock(),
                $invalidKeys ? 'https://issuer.example.invalid' : '',
                'invented-audience',
                'primary',
                $invalidKeys ? 'invalid synthetic key' : sodium_crypto_sign_secretkey($pair),
                ['primary' => sodium_crypto_sign_publickey($pair)],
            );
            self::fail('Invalid trusted JWT configuration must refuse service construction.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame($invalidKeys ? 'jwt.invalid_keys' : 'jwt.invalid_policy', $failure->getMessage());
            foreach (['application/json', 'application/xml'] as $accept) {
                $response = $this->respond($failure, $accept);
                $this->assertProblem($response, 503, 'security.unavailable');
                self::assertStringNotContainsString($failure->getMessage(), (string) $response->getContent());
                self::assertStringNotContainsString('invalid synthetic key', (string) $response->getContent());
            }
        }
    }
}
