<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use ApiPlatform\Metadata\Get;
use Calendify\Core\Api\PersonalUse\PrivateFeedsInterface;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\Serializer\XmlOccurrencePageEncoder;
use Calendify\Core\Module\Personal\Http\State\FeedCredentialsState;
use Calendify\Core\Module\Personal\Http\State\PrivateFeedProvider;
use Calendify\Core\Shared\Http\ApiContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class PrivateFeedHttpTest extends TestCase
{
    /** @return iterable<array{string,string}> */
    public static function formats(): iterable
    {
        yield ['ics', 'text/calendar'];
        yield ['rss', 'application/rss+xml'];
        yield ['atom', 'application/atom+xml'];
    }

    #[DataProvider('formats')]
    public function testSecretScopedExportNeedsNoAccountAndDoesNotSelectCredentialManagement(
        string $format,
        string $mediaType,
    ): void {
        $request = Request::create('/api/v1/feeds/export.' . $format);
        $request->headers->set('X-Calendify-Feed', 'synthetic-feed-secret');
        $context = $this->context($request);
        $feeds = $this->createMock(PrivateFeedsInterface::class);
        $feeds
            ->expects(self::once())->method('read')->with('synthetic-feed-secret', $format, null)
            ->willReturn(
                new FormattedPublication('complete synthetic feed', $mediaType, $format, '2026-11-01', '2026-11-08', 2),
            );
        $feeds->expects(self::never())->method('page');
        $provider = new PrivateFeedProvider(
            $context,
            new OccurrenceResponses($context, new JsonOccurrencePageEncoder(), new XmlOccurrencePageEncoder()),
            $feeds,
        );
        $response = $provider->provide(
            new Get(name: 'a_name_that_cannot_select_credential_management', formats: [$format => [$mediaType]]),
        );
        self::assertSame('complete synthetic feed', $response->getContent());
        self::assertSame($mediaType, $response->headers->get('Content-Type'));
        self::assertSame('2', $response->headers->get('X-Calendify-Event-Count'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    private function context(Request $request): ApiContext
    {
        $stack = new RequestStack();
        $stack->push($request);

        return new ApiContext(
            $stack,
            new TokenStorage(),
            true,
            new UrlGenerator(new RouteCollection(), new RequestContext()),
        );
    }

    public function testFeedSecretCannotReplaceTheAccountForCredentialManagement(): void
    {
        $request = Request::create('/api/v1/account/feed-credentials');
        $request->headers->set('X-Calendify-Feed', 'synthetic-feed-secret');
        $feeds = $this->createMock(PrivateFeedsInterface::class);
        $feeds->expects(self::never())->method('read');
        $feeds->expects(self::never())->method('page');
        try {
            (new FeedCredentialsState($this->context($request), $feeds))->provide(
                new Get(name: 'calendify_private_feed_ics'),
            );
            self::fail('Credential management must require its account actor.');
        } catch (HttpException $failure) {
            self::assertSame(401, $failure->getStatusCode());
        }
    }
}
