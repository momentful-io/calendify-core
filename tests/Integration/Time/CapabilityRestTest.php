<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Time;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Host\ApiAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Temporal\RunOccurrencesInterface;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Tests\Fixtures\Accounts\SyntheticSocialBrowser;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices;
use Calendify\Core\Tests\Fixtures\Importing\InventedImportDocument;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CapabilityApiKernel;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Public HTTP capability bindings through the supplied Core bundle, real router, State and serialization. */
final class CapabilityRestTest extends TestCase
{
    private PublicationScenario $s;
    private CapabilityApiKernel $kernel;
    private string $directory;

    /** @return iterable<string,array{bool}> */
    public static function streamConfigurations(): iterable
    {
        yield 'personal stream enabled' => [true];
        yield 'personal stream disabled' => [false];
    }

    public function testAllFiveProviderRoleRoutesHaveRealAnonymousAndAuthenticatedAdmission(): void
    {
        $applicant = $this->s->accounts->active('Applicant', 'applicant@example.invalid');
        $dummy = Identity::create();
        foreach (
            [
                ['GET', '/account/provider-role-requests', ''],
                ['GET', '/provider-role-requests/pending', ''],
                ['POST', '/account/provider-role-requests', '{"reason":"Synthetic publishing request"}'],
                ['POST', '/account/provider-role-requests/' . $dummy . '/withdraw', ''],
                ['POST', '/provider-role-requests/' . $dummy . '/review', '{"approve":false}'],
            ] as [$method, $path, $body]
        ) {
            $this->expectStatus(401, $this->request($method, $path, $body));
        }
        $this->expectStatus(200, $this->request('GET', '/account/provider-role-requests', actor: $applicant));
        $requested = $this->expectStatus(
            200,
            $this->request(
                'POST',
                '/account/provider-role-requests',
                '{"reason":"Synthetic publishing request"}',
                $applicant,
            ),
        );
        $id = $this->body($requested)['id'];
        $pending = $this->expectStatus(
            200,
            $this->request('GET', '/provider-role-requests/pending', actor: $this->s->admin),
        );
        self::assertSame($id, $this->body($pending)['items'][0]['id']);
        $withdrawn = $this->expectStatus(
            200,
            $this->request('POST', '/account/provider-role-requests/' . $id . '/withdraw', actor: $applicant),
        );
        self::assertSame('withdrawn', $this->body($withdrawn)['state']);
        $again = $this->expectStatus(
            200,
            $this->request(
                'POST',
                '/account/provider-role-requests',
                '{"reason":"Another synthetic request"}',
                $applicant,
            ),
        );
        $reviewed = $this->expectStatus(
            200,
            $this->request(
                'POST',
                '/provider-role-requests/' . $this->body($again)['id'] . '/review',
                '{"approve":false}',
                $this->s->admin,
            ),
        );
        self::assertSame('rejected', $this->body($reviewed)['state']);
    }

    private function expectStatus(int $status, Response $response): Response
    {
        self::assertSame(
            $status,
            $response->getStatusCode(),
            (string) $response->headers->get('X-Synthetic-Failure') . ' ' . (string) $response->getContent(),
        );

        return $response;
    }

    /** @param array<string,string> $headers */
    private function request(
        string $method,
        string $path,
        string $body = '',
        ?AuthenticatedAccount $actor = null,
        array $headers = [],
    ): Response {
        $request = Request::create('/api/v1' . $path, $method, server: [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '192.0.2.66',
        ], content: $body);
        if ('' === $body) {
            $request->headers->remove('Content-Type');
        }
        $extension = pathinfo((string) parse_url($path, PHP_URL_PATH), PATHINFO_EXTENSION);
        $mime = ['ics' => 'text/calendar', 'rss' => 'application/rss+xml', 'atom' => 'application/atom+xml'][$extension]
            ?? 'application/json';
        $request->headers->set('Accept', $mime);
        $request->attributes->set('_synthetic_api_actor', $actor);
        $request->setSession(new Session(new MockArraySessionStorage()));
        foreach ($headers as $key => $value) {
            $request->headers->set($key, $value);
        }
        $response = $this->kernel->handle($request);
        $response->headers->set('X-Synthetic-Failure', (string) $request->attributes->get('_synthetic_failure', ''));
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /** @return array<string,mixed> */
    private function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testLoginMethodsAndCollectionHistoryUseTheirRegisteredProviders(): void
    {
        $this->expectStatus(401, $this->request('GET', '/account/login-methods'));
        $methods = $this->expectStatus(200, $this->request('GET', '/account/login-methods', actor: $this->s->owner));
        self::assertTrue($this->body($methods)['has_local_password']);
        $root = $this->s->calendar();
        foreach ([null, $this->s->owner] as $actor) {
            $history = $this->expectStatus(
                200,
                $this->request(
                    'GET',
                    '/collections/' . $root->id . '/history?asOf=2026-11-01T00:00:00.000000Z',
                    actor: $actor,
                ),
            );
            self::assertStringContainsString((string) $root->id, (string) $history->getContent());
        }
    }

    public function testImportSourceAndRunStatusReachTheActualNonlockingOperations(): void
    {
        $imports = (new ImportServices())->create($this->s->connection, $this->s->accounts->clock, [new EventType()]);
        $source = $imports->sources->register(
            $this->s->owner,
            $this->s->publisher,
            'kernel.status',
            'synthetic.notes:1',
        );
        $run = Identity::create();
        $imports->runs->begin(
            $this->s->owner,
            $source->id,
            $run,
            '1',
            InventedImportDocument::create($this->s->publisher),
        );
        foreach (['/import-sources/' . $source->id, '/import-sources/' . $source->id . '/runs/' . $run] as $path) {
            $this->expectStatus(401, $this->request('GET', $path));
            $this->expectStatus(200, $this->request('GET', $path, actor: $this->s->owner));
        }
    }

    public function testMalformedProgrammeRunExportKeepsAuthenticationBeforeIdentityParsing(): void
    {
        foreach (['ics', 'rss', 'atom'] as $format) {
            $path = '/account/programme-runs/malformed/export.' . $format . '?dateFrom=2026-11-01&dateUntil=2026-11-08';
            $anonymous = $this->expectStatus(401, $this->request('GET', $path));
            self::assertStringContainsString('authentication.required', (string) $anonymous->getContent());
            $authenticated = $this->expectStatus(422, $this->request('GET', $path, actor: $this->s->owner));
            self::assertStringContainsString('request.invalid', (string) $authenticated->getContent());
        }
    }

    public function testFeedManagementAndAnonymousSecretScopedDelivery(): void
    {
        $root = $this->s->calendar();
        $body = json_encode(['kind' => 'collection', 'target' => (string) $root->id], JSON_THROW_ON_ERROR);
        $this->expectStatus(401, $this->request('GET', '/account/feed-credentials'));
        $this->expectStatus(401, $this->request('POST', '/account/feed-credentials', $body));
        $issued = $this->body(
            $this->expectStatus(201, $this->request('POST', '/account/feed-credentials', $body, $this->s->owner)),
        );
        $this->expectStatus(200, $this->request('GET', '/account/feed-credentials', actor: $this->s->owner));
        foreach (['ics', 'rss', 'atom'] as $format) {
            $path = '/feeds/export.' . $format . '?dateFrom=2026-11-01&dateUntil=2026-11-08';
            $this->expectStatus(404, $this->request('GET', $path));
            $this->expectStatus(
                200,
                $this->request('GET', $path, headers: ['X-Calendify-Feed' => $issued['credential']]),
            );
        }
        $this->expectStatus(401, $this->request('POST', '/account/feed-credentials/' . $issued['id'] . '/rotation'));
        $rotated = $this->body(
            $this->expectStatus(
                201,
                $this->request(
                    'POST',
                    '/account/feed-credentials/' . $issued['id'] . '/rotation',
                    actor: $this->s->owner,
                ),
            ),
        );
        $this->expectStatus(
            404,
            $this->request('GET', '/feeds/export.ics', headers: ['X-Calendify-Feed' => $issued['credential']]),
        );
        $this->expectStatus(401, $this->request('DELETE', '/account/feed-credentials/' . $issued['id']));
        $this->expectStatus(
            204,
            $this->request('DELETE', '/account/feed-credentials/' . $rotated['id'], actor: $this->s->owner),
        );
        $this->expectStatus(
            404,
            $this->request('GET', '/feeds/export.ics', headers: ['X-Calendify-Feed' => $rotated['credential']]),
        );
    }

    public function testVocabularyPatchUsesTypedStateThroughTheKernel(): void
    {
        $services = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $category = $services
            ->categories()->create($this->s->owner, $this->s->publisher, new CategoryDetails('original', 'Original'));
        $location = $services
            ->locations()->create($this->s->owner, $this->s->publisher, new LocationDetails('Original hall'));
        $person = $services
            ->people()->create($this->s->owner, $this->s->publisher, new PersonDetails('Original person'));
        foreach (
            [
                ['categories', 'category', $category->id, ['details' => ['key' => 'changed', 'label' => 'Changed']]],
                ['locations', 'location', $location->id, ['address' => ['label' => 'Changed hall']]],
                ['people', 'person', $person->id, ['details' => ['displayName' => 'Changed person']]],
            ] as [$path, $kind, $id, $fields]
        ) {
            $body = json_encode($fields, JSON_THROW_ON_ERROR);
            $tag = EntityTags::aggregateTag($kind, $id, '1');
            $this->expectStatus(
                401,
                $this->request('PATCH', '/' . $path . '/' . $id, $body, headers: ['If-Match' => $tag]),
            );
            $saved = $this->expectStatus(
                200,
                $this->request('PATCH', '/' . $path . '/' . $id, $body, $this->s->owner, ['If-Match' => $tag]),
            );
            self::assertSame(EntityTags::aggregateTag($kind, $id, '2'), $saved->getEtag());
            $this->expectStatus(
                412,
                $this->request('PATCH', '/' . $path . '/' . $id, $body, $this->s->owner, ['If-Match' => $tag]),
            );
        }
    }

    #[DataProvider('streamConfigurations')]
    public function testPublicRunOccurrencesBindingExecutesRealOwnedTemporalSelection(bool $enabled): void
    {
        $this->kernel = new CapabilityApiKernel(
            $this->directory,
            FixturePolicies::roles($this->s->connection),
            personalStream: $enabled,
        );
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $api = $container->get('synthetic.api');
        self::assertInstanceOf(CalendifyApi::class, $api);
        $reader = $container->get(RunOccurrencesInterface::class);
        self::assertInstanceOf(RunOccurrencesInterface::class, $reader);
        self::assertSame($reader, $api->runOccurrences);
        self::assertSame($enabled, null !== $api->personalStream);
        $programme = $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.programme',
                'en',
                'Run programme',
                'run-programme',
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}',
                'public',
                'published',
            ),
        );
        $entry = $api->entries->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher,
                'calendify.entry',
                'en',
                'Relative entry',
                'relative-entry',
                '{"schema":"urn:calendify:payload:content-entry:1","data":{}}',
                'public',
                'published',
                RelativeTimeDefinition::date(2),
            ),
        );
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($programme->id, $entry->id),
            $programme->version,
        );
        $runs = $api->programmeRuns ?? self::fail('Programme starts must be supplied.');
        $start = $runs->start($this->s->owner, Identity::create(), $programme->id, '2026-11-10', 'UTC');
        $window = ViewerWindow::create(
            CivilDate::fromString('2026-11-01'),
            CivilDate::fromString('2026-12-01'),
            new DateTimeZone('UTC'),
        )->evaluation;
        $rows = $reader->read($this->s->owner, $window);
        self::assertCount(1, $rows);
        self::assertSame('2026-11-12', $rows[0]->time->startDate);
        self::assertSame((string) $start->id, (string) $rows[0]->target->run);
        self::assertSame([], $reader->read($this->s->admin, $window));
    }

    public function testSocialCallbackAndCompletionKeepRealSingleUseIdentityAndSessionWrites(): void
    {
        $socialActor = InjectedServices::make(
            SocialSignupWorkflow::class,
            [$this->s->connection, new SocialSignupConfiguration(true), new RegistrationIdentityPolicy()],
        )->create(
            new ProviderIdentity('synthetic.github', 'synthetic-kernel-subject'),
            $this->s->accounts->clock->now(),
        );
        $this->kernel->boot();
        $provider = $this->kernel->getContainer()->get(SyntheticSocialBrowser::class);
        self::assertInstanceOf(SyntheticSocialBrowser::class, $provider);
        foreach (['GET', 'POST'] as $method) {
            $provider->authorization('synthetic-state');
            $path = '/social/synthetic.github/' . ('GET' === $method
                    ? 'callback?code=synthetic-complete&state=synthetic-state' : 'complete');
            $response = $this->expectStatus(
                200,
                $this->request(
                    $method,
                    $path,
                    'POST' === $method ? '{"code":"synthetic-complete","state":"synthetic-state"}' : '',
                ),
            );
            self::assertSame('Bearer', $this->body($response)['token_type']);
            self::assertNotEmpty($this->body($response)['access_token']);
            $authentication = $this->kernel->getContainer()->get(ApiAuthenticationInterface::class);
            self::assertInstanceOf(ApiAuthenticationInterface::class, $authentication);
            self::assertSame(
                (string) $socialActor->id,
                (string) $authentication->authenticate($this->body($response)['access_token'])->id,
            );
            $this->expectStatus(
                409,
                $this->request(
                    $method,
                    $path,
                    'POST' === $method ? '{"code":"synthetic-complete","state":"synthetic-state"}' : '',
                ),
            );
        }
        self::assertSame(
            2,
            (int) $this->s->connection->fetchOne(
                'SELECT COUNT(*) FROM account_action WHERE account_id=? AND kind=?',
                [$this->s->accounts->internal($socialActor), 'refresh'],
            ),
        );
    }

    public function testEditorialTransportUsesEffectiveAudienceAndOpaqueDeletionDenials(): void
    {
        $parent = $this->s->calendar('transport-private-main', 'private');
        $child = $this->s->event('transport-following-child');
        $this->s->connection->insert(
            'collection_item',
            [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $this->s->internal($parent->id),
                'child_id' => $this->s->internal($child->id),
                'position' => 0,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $this->s->connection->executeStatement(
            "UPDATE publication SET main_collection_id=?,visibility_inheritance='follow_main' WHERE id=?",
            [$this->s->internal($parent->id), $this->s->internal($child->id)],
        );
        $editor = $this->s->editor('TransportBlindEditor', ['event.manage']);
        $itemPath = '/editorial/publications/' . $child->id;
        $item = $this->body($this->expectStatus(200, $this->request('GET', $itemPath, actor: $editor)));
        self::assertNull($item['preview']);
        self::assertNull($item['type']);
        self::assertNull($item['title']);
        $this->expectStatus(404, $this->request('GET', '/entries/' . $child->id, actor: $editor));
        $page = $this->body(
            $this->expectStatus(
                200,
                $this->request(
                    'GET',
                    '/editorial/publishers/' . $this->s->publisher . '/publications?type=calendify.event&limit=1',
                    actor: $editor,
                ),
            ),
        );
        self::assertSame([], $page['items']);
        self::assertNull($page['nextAfter']);
        $ownerItem = $this->body($this->expectStatus(200, $this->request('GET', $itemPath, actor: $this->s->owner)));
        self::assertSame('calendify.event', $ownerItem['type']);
        self::assertNotNull($ownerItem['preview']);
        $visitor = $this->s->accounts->active('TransportVisitor', 'transport-visitor@example.invalid');
        foreach ([$child->id, Identity::create()] as $id) {
            $denied = $this->body(
                $this->expectStatus(
                    404,
                    $this->request(
                        'DELETE',
                        '/entries/' . $id,
                        actor: $visitor,
                        headers: ['If-Match' => EntityTags::aggregateTag('publication', $id, '1')],
                    ),
                ),
            );
            self::assertSame('resource.not_found', $denied['code']);
        }
        $this->s->connection->executeStatement(
            "UPDATE publication SET visibility_inheritance='locked' WHERE id=?",
            [$this->s->internal($child->id)],
        );
        $locked = $this->body($this->expectStatus(200, $this->request('GET', $itemPath, actor: $editor)));
        self::assertSame('calendify.event', $locked['type']);
        self::assertNotNull($locked['preview']);
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        $this->directory = sys_get_temp_dir() . '/calendify-capability-rest-' . bin2hex(random_bytes(8));
        $this->kernel = new CapabilityApiKernel(
            $this->directory,
            FixturePolicies::roles($this->s->connection),
            personalStream: true,
        );
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        $this->s->connection->close();
        (new Filesystem())->remove($this->directory);
    }
}
