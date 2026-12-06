<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\PublicationExportsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Module\Accounts\Http\Security\ApiPrincipal;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\Serializer\XmlOccurrencePageEncoder;
use Calendify\Core\Module\Personal\Http\Resource\FavoriteSessionsExportResource;
use Calendify\Core\Module\Personal\Http\Resource\ProgrammeRunExportResource;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunExportProvider;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionExportResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryExportResource;
use Calendify\Core\Shared\Http\ApiContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class PublicationExportHttpTest extends TestCase
{
    /** @return iterable<string,array{bool}> */
    public static function malformedRunRequests(): iterable
    {
        yield 'anonymous' => [false];
        yield 'authenticated' => [true];
    }

    /** @return iterable<string,array{class-string,non-empty-string,bool,bool,string}> */
    public static function exports(): iterable
    {
        foreach (
            [
                [ProgrammeRunExportResource::class, 'exportProgrammeRun', true, true],
                [FavoriteSessionsExportResource::class, 'exportFavoriteSessions', true, false],
                [EntryExportResource::class, 'exportEntry', false, true],
                [CollectionExportResource::class, 'exportCollection', false, true],
            ] as [$resource, $method, $personal, $subject]
        ) {
            foreach (['ics', 'rss', 'atom'] as $format) {
                yield $method . ' ' . $format => [$resource, $method, $personal, $subject, $format];
            }
        }
    }

    /**
     * @param class-string $resourceClass
     * @param non-empty-string $method
     */
    #[DataProvider('exports')]
    public function testDomainAndFormatComeFromTheRegisteredExportNotTheOperationName(
        string $resourceClass,
        string $method,
        bool $personal,
        bool $subject,
        string $format,
    ): void {
        $operation = $this->operation($resourceClass, $format);
        $id = Identity::fromString('00000000-0000-4000-8000-000000000123');
        $actor = $personal ? new AuthenticatedAccount(Identity::fromString('00000000-0000-4000-8000-000000000456'), '1')
            : null;
        $path = $operation->getUriTemplate();
        self::assertIsString($path);
        $request = Request::create(
            '/api/v1' . str_replace('{id}', (string) $id, $path) . '?dateFrom=2026-11-01&dateUntil=2026-11-08',
        );
        $context = $this->context($request, $actor);
        $exports = $this->createMock(PublicationExportsInterface::class);
        $query = self::callback(
            static fn(OccurrenceQuery $query): bool => '2026-11-01' === $query->dateFrom
                && '2026-11-08' === $query->dateUntil,
        );
        $arguments = $subject ? [$actor, $id, $query, $format] : [$actor, $query, $format];
        $formats = $operation->getFormats();
        self::assertIsArray($formats);
        self::assertArrayHasKey($format, $formats);
        $mediaTypes = $formats[$format];
        self::assertIsArray($mediaTypes);
        $mediaType = $mediaTypes[0] ?? self::fail('A registered export needs its media type.');
        $output = new FormattedPublication(
            'synthetic complete export',
            $mediaType,
            $format,
            '2026-11-01',
            '2026-11-08',
            42,
        );
        $exports->expects(self::once())->method($method)->with(...$arguments)->willReturn($output);
        foreach (['exportProgrammeRun', 'exportFavoriteSessions', 'exportEntry', 'exportCollection'] as $other) {
            if ($method !== $other) {
                $exports->expects(self::never())->method($other);
            }
        }
        $provider = $operation->getProvider();
        self::assertIsString($provider);
        $state = new $provider(
            $context, new MockClock('2026-10-27T12:00:00+00:00'),
            new OccurrenceResponses($context, new JsonOccurrencePageEncoder(), new XmlOccurrencePageEncoder()), $exports,
        );
        self::assertInstanceOf(ProviderInterface::class, $state);
        $response = $state->provide(
            $operation->withName('a_name_that_cannot_select_a_different_domain'),
            ['id' => (string) $id],
        );
        self::assertInstanceOf(Response::class, $response);
        self::assertSame($output->body, $response->getContent());
        self::assertSame($mediaType, $response->headers->get('Content-Type'));
        self::assertSame('42', $response->headers->get('X-Calendify-Event-Count'));
        self::assertSame('2026-11-01', $response->headers->get('X-Calendify-Horizon-From'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertTrue($request->attributes->get('_calendify_private_read'));
    }

    /** @param class-string $resource */
    private function operation(string $resource, string $format): Get
    {
        $metadata = (new ReflectionClass($resource))->getAttributes(ApiResource::class)[0]->newInstance();
        foreach ($metadata->getOperations() ?? [] as $operation) {
            if ($operation instanceof Get && \is_array($operation->getFormats())
                && isset($operation->getFormats()[$format])) {
                return $operation;
            }
        }
        self::fail('The registered export format must exist.');
    }

    private function context(Request $request, ?AuthenticatedAccount $actor): ApiContext
    {
        $stack = new RequestStack();
        $stack->push($request);
        $tokens = new TokenStorage();
        if (null !== $actor) {
            $tokens->setToken(new UsernamePasswordToken(new ApiPrincipal($actor), 'core', ['ROLE_CORE_CLIENT']));
        }

        return new ApiContext($stack, $tokens, true, new UrlGenerator(new RouteCollection(), new RequestContext()));
    }

    /** Authentication precedes parsing the owner-private run identity. */
    #[DataProvider('malformedRunRequests')]
    public function testMalformedRunIdentityKeepsAudienceSpecificError(bool $authenticated): void
    {
        $operation = $this->operation(ProgrammeRunExportResource::class, 'ics');
        $request = Request::create(
            '/api/v1/account/programme-runs/malformed/export.ics?dateFrom=2026-11-01&dateUntil=2026-11-08',
        );
        $actor = $authenticated ? new AuthenticatedAccount(Identity::create(), '1') : null;
        $context = $this->context($request, $actor);
        $exports = $this->createMock(PublicationExportsInterface::class);
        $exports->expects(self::never())->method('exportProgrammeRun');
        $provider = new ProgrammeRunExportProvider(
            $context,
            new MockClock('2026-10-27T12:00:00+00:00'),
            new OccurrenceResponses($context, new JsonOccurrencePageEncoder(), new XmlOccurrencePageEncoder()),
            $exports,
        );
        try {
            $provider->provide($operation, ['id' => 'malformed']);
            self::fail('Malformed identity cannot reach the Library.');
        } catch (HttpException $failure) {
            self::assertFalse($authenticated);
            self::assertSame(401, $failure->getStatusCode());
            self::assertSame('authentication.required', $failure->getMessage());
        } catch (InvalidInput $failure) {
            self::assertTrue($authenticated);
            self::assertSame('identity.invalid', $failure->detailCode());
        }
    }
}
