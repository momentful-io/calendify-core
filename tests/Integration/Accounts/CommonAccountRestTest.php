<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Shared\AggregateApiKernel;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Actual common account routing, serialization, conditional reads and sparse PATCH against Core SQL. */
final class CommonAccountRestTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private Accounts $api;
    private AuthenticatedAccount $actor;
    private AggregateApiKernel $kernel;
    private string $directory;

    public function testManagedAndHumanPatchesUseTheSameAccountOperationAndRepresentationAwareTags(): void
    {
        $managed = $this->api->createManaged($this->actor, 'Invented festival', 'public');
        $path = '/api/v1/accounts/' . $managed->id;
        $json = $this->request('GET', $path);
        self::assertSame(200, $json->getStatusCode(), (string) $json->getContent());
        $profile = json_decode((string) $json->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('managed', $profile['kind']);
        self::assertArrayNotHasKey('username', $profile);
        self::assertArrayNotHasKey('preferences', $profile);
        $xml = $this->request(
            'GET',
            $path,
            mime: 'application/xml',
            headers: ['If-None-Match' => (string) $json->getEtag()],
        );
        self::assertSame(200, $xml->getStatusCode(), (string) $xml->getContent());
        self::assertNotSame($json->getEtag(), $xml->getEtag());
        self::assertSame(
            304,
            $this
                ->request('GET', $path, mime: 'application/xml', headers: ['If-None-Match' => (string) $xml->getEtag()])
                ->getStatusCode(),
        );
        $saved = $this->request(
            'PATCH',
            $path,
            '{"displayName":"Updated festival","website":"https://example.invalid/festival","publicSlug":"festival"}',
            (string) $json->getEtag(),
        );
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getContent());
        self::assertSame(EntityTags::aggregateTag('account', $managed->id, '2'), $saved->getEtag());
        self::assertSame($path, $saved->headers->get('Content-Location'));
        self::assertSame(['id', 'version', 'warnings'],
            array_keys(json_decode((string) $saved->getContent(), true, flags: JSON_THROW_ON_ERROR)));
        $cleared = $this->request(
            'PATCH',
            $path,
            '<request xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><website xsi:nil="true"/></request>',
            (string) $saved->getEtag(),
            'application/xml',
        );
        self::assertSame(200, $cleared->getStatusCode(), (string) $cleared->getContent());
        self::assertNull($this->api->profile($this->actor, $managed->id)?->website);
        self::assertSame('Updated festival', $this->api->profile($this->actor, $managed->id)?->displayName);
        self::assertSame(
            412,
            $this
                ->request('PATCH', $path, '{"biography":"Stale"}', (string) $saved->getEtag())->getStatusCode(),
        );
        $own = $this->api->settings($this->actor);
        $human = $this->request(
            'PATCH',
            '/api/v1/accounts/' . $this->actor->id,
            '{"displayName":"Human profile"}',
            EntityTags::aggregateTag('account', $this->actor->id, $own->version),
        );
        self::assertSame(200, $human->getStatusCode(), (string) $human->getContent());
        self::assertSame('Human profile', $this->api->settings($this->actor)->displayName);
    }

    /** Send only invented request data through the actual adapter and capture safe diagnostics.
     * @param array<string,string> $headers
     */
    private function request(
        string $method,
        string $path,
        string $body = '',
        ?string $tag = null,
        string $mime = 'application/json',
        array $headers = [],
    ): Response {
        $request = Request::create($path, $method, server: [
            'HTTP_ACCEPT' => $mime,
            'CONTENT_TYPE' => $mime,
            'HTTPS' => 'on',
        ], content: $body);
        $request->attributes->set('_synthetic_api_actor', $this->actor);
        if (null !== $tag) {
            $request->headers->set('If-Match', $tag);
        }
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    public function testCommonAvatarUriChecksTheTargetAccountVersionAndPrivateProfileRights(): void
    {
        $managed = $this->api->createManaged($this->actor, 'Avatar festival', 'public');
        $this->kernel->boot();
        $api = $this->kernel->getContainer()->get('synthetic.api');
        self::assertInstanceOf(CalendifyApi::class, $api);
        self::assertNotNull($api->media);
        $asset = $api->media->upload(
            $this->actor,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented holder'),
            $managed->id,
        );
        $path = '/api/v1/accounts/' . $managed->id . '/avatar';
        $body = json_encode(['asset' => (string) $asset->id, 'assetVersion' => $asset->version], JSON_THROW_ON_ERROR);
        $saved = $this->request('PUT', $path, $body, EntityTags::aggregateTag('account', $managed->id, '1'));
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getContent());
        self::assertSame(['id' => (string) $managed->id, 'version' => '2', 'hasAvatar' => true],
            json_decode((string) $saved->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(EntityTags::aggregateTag('account', $managed->id, '2'), $saved->getEtag());
        self::assertSame(
            412,
            $this
                ->request(
                    'PUT',
                    $path,
                    '{"asset":null,"assetVersion":null}',
                    EntityTags::aggregateTag('account', $managed->id, '1'),
                )->getStatusCode(),
        );
        self::assertSame(200, $this->request('GET', $path . '/image', mime: 'image/png')->getStatusCode());
        $bob = $this->accounts->active('PrivateBob', 'private.bob@example.invalid');
        $before = $this->api->settings($bob);
        $denied = $this->request(
            'PUT',
            '/api/v1/accounts/' . $bob->id . '/avatar',
            '{"asset":null,"assetVersion":null}',
            EntityTags::aggregateTag('account', $bob->id, $before->version),
        );
        self::assertSame(404, $denied->getStatusCode(), (string) $denied->getContent());
        self::assertSame($before->version, $this->api->settings($bob)->version);
    }

    protected function setUp(): void
    {
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
        $this->api = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]);
        $this->actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->accounts->grant($this->actor, $this->accounts->role(['publisher.create']));
        $this->directory = sys_get_temp_dir() . '/calendify-common-account-http-' . bin2hex(random_bytes(8));
        $this->kernel = new AggregateApiKernel($this->directory, FixturePolicies::roles($this->connection));
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        $this->connection->close();
        (new Filesystem())->remove($this->directory);
    }
}
