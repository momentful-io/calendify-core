<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\AggregateApiKernel;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use DomainException;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AggregateRestTest extends TestCase
{
    private PublicationScenario $s;
    private AggregateApiKernel $kernel;
    private string $directory;
    private string $failure = '';

    public function testCollectionsKeepMainSelectionThroughLibraryAndJsonXmlAggregatePatches(): void
    {
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $programme = fn(string $slug): Identity => $api->collections->create(
            $this->s->owner,
            new PublicationDraft(
                $this->s->publisher, 'calendify.programme', 'en', $slug, $slug,
                '{"schema":"urn:calendify:payload:collection-programme:1","data":{}}', 'public', 'published',
            ),
        )->id;
        $parent = $programme('main-parent');
        $child = $programme('main-child');
        $unrelated = $programme('unrelated-main');
        $api->collections->attach(
            $this->s->owner,
            Identity::create(),
            new MembershipDraft($parent, $child),
            $this->s->version($parent),
        );
        $patch = CollectionPatch::in('en')->withMainCollection($parent);
        $selected = $api->collections->update($this->s->owner, $child, $this->s->version($child), $patch);
        self::assertSame('2', $selected->version);
        self::assertSame(
            $this->s->internal($parent),
            (string) $this->s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE id=?',
                [$this->s->internal($child)],
            ),
        );
        self::assertSame(PublicationKind::Collection, $api->editorial->mainCollectionChoices($this->s->owner, $child)->kind);
        $path = '/api/v1/collections/' . $child;
        $read = $this->request('GET', $path);
        self::assertSame(200, $read->getStatusCode(), (string) $read->getContent());
        $omitted = $this->request('PATCH', $path, '{"title":"Same selected parent"}', $read->getEtag());
        self::assertSame(200, $omitted->getStatusCode(), (string) $omitted->getContent());
        self::assertSame(
            $this->s->internal($parent),
            (string) $this->s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE id=?',
                [$this->s->internal($child)],
            ),
        );
        $cleared = $this->request(
            'PATCH',
            $path,
            '<request xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><mainCollection xsi:nil="true"/></request>',
            $omitted->getEtag(),
            'application/xml',
        );
        self::assertSame(200, $cleared->getStatusCode(), (string) $cleared->getContent());
        self::assertNull(
            $this->s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE id=?',
                [$this->s->internal($child)],
            ),
        );
        $saved = $this->request(
            'PATCH',
            $path,
            json_encode(['mainCollection' => (string) $parent], JSON_THROW_ON_ERROR),
            $cleared->getEtag(),
        );
        self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
        self::assertSame(
            412,
            $this
                ->request('PATCH', $path, '{"mainCollection":null}', $cleared->getEtag())->getStatusCode(),
        );
        $version = $this->s->version($child);
        try {
            $api->collections->update($this->s->owner, $child, $version, $patch->withMainCollection($unrelated));
            self::fail('A selected parent still requires an existing membership.');
        } catch (DomainException $failure) {
            self::assertSame('membership.main_requires_membership', $failure->getMessage());
        }
        $other = $this->s->accounts->active('OtherMainEditor', 'other-main@example.invalid');
        try {
            $api->collections->update($other, $child, $version, $patch->withoutMainCollection());
            self::fail('An unrelated human cannot change the main collection.');
        } catch (AuthorizationDenied) {
            self::assertSame($version, $this->s->version($child));
        }
        $programmeEditor = $this->s->editor('MainProgrammeEditor', ['programme.manage']);
        $api->collections->update($programmeEditor, $child, $version, $patch->withoutMainCollection());
        self::assertNull(
            $this->s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE id=?',
                [$this->s->internal($child)],
            ),
        );
    }

    /** Send a synthetic request with optional conditional read headers.
     * @param array<string,string> $headers
     */
    private function request(
        string $method,
        string $path,
        string $body = '',
        ?string $tag = null,
        string $mime = 'application/json',
        ?AuthenticatedAccount $actor = null,
        array $headers = [],
    ): Response {
        $request = Request::create($path, $method, server: [
            'HTTP_ACCEPT' => $mime,
            'CONTENT_TYPE' => $mime,
            'HTTPS' => 'on',
        ], content: $body);
        $request->attributes->set('_synthetic_api_actor', $actor ?? $this->s->owner);
        if (null !== $tag) {
            $request->headers->set('If-Match', $tag);
        }
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $this->kernel->handle($request);
        $this->failure = (string) $request->attributes->get('_synthetic_failure', '');
        $this->kernel->terminate($request, $response);

        return $response;
    }

    public function testActualJsonAndXmlPatchReturnRepresentationNextTagAndBodylessDelete(): void
    {
        $event = $this->s->event();
        $path = '/api/v1/entries/' . $event->id;
        $read = $this->request('GET', $path);
        self::assertSame(200, $read->getStatusCode(), (string) $read->getContent());
        self::assertNotSame(EntityTags::aggregateTag('publication', $event->id, '1'), $read->getEtag());
        self::assertSame('1', EntityTags::expectedVersion($read->getEtag(), 'publication', $event->id));
        $saved = $this->request('PATCH', $path, '{"title":"JSON saved"}', $read->getEtag());
        self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
        self::assertSame(
            'JSON saved',
            json_decode((string) $saved->getContent(), true, flags: JSON_THROW_ON_ERROR)['title'],
        );
        self::assertSame(EntityTags::aggregateTag('publication', $event->id, '2'), $saved->getEtag());
        self::assertSame($path, $saved->headers->get('Content-Location'));
        $xml = $this->request(
            'PATCH',
            $path,
            '<request><title>XML saved</title><categories/><people/></request>',
            $saved->getEtag(),
            'application/xml',
        );
        self::assertSame(200, $xml->getStatusCode(), (string) $xml->getContent());
        self::assertStringContainsString('<title>XML saved</title>', (string) $xml->getContent());
        self::assertSame(EntityTags::aggregateTag('publication', $event->id, '3'), $xml->getEtag());
        self::assertSame(412, $this->request('DELETE', $path, '', $saved->getEtag())->getStatusCode());
        $deleted = $this->request('DELETE', $path, '', $xml->getEtag());
        self::assertSame(204, $deleted->getStatusCode(), (string) $deleted->getContent() . ' ' . $this->failure);
        self::assertSame('', (string) $deleted->getContent());
        self::assertSame(404, $this->request('GET', $path)->getStatusCode());
    }

    public function testBlindPatchReturnsOnlyAcknowledgementAndDeniedFieldRollsBack(): void
    {
        $event = $this->s->event(visibility: 'private');
        $editor = $this->s->editor('Blind', ['event.manage']);
        $path = '/api/v1/entries/' . $event->id;
        $tag = EntityTags::aggregateTag('publication', $event->id, '1');
        $denied = $this->request('PATCH', $path, '{"title":"Must roll back","categories":[]}', $tag, actor: $editor);
        self::assertSame(403, $denied->getStatusCode(), (string) $denied->getContent());
        self::assertSame(['categories'],
            json_decode((string) $denied->getContent(), true, flags: JSON_THROW_ON_ERROR)['fields']);
        self::assertSame('1', $this->s->version($event->id));
        $saved = $this->request('PATCH', $path, '{"title":"Blind saved"}', $tag, actor: $editor);
        self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
        self::assertSame(['id', 'version', 'warnings'],
            array_keys(json_decode((string) $saved->getContent(), true, flags: JSON_THROW_ON_ERROR)));
        self::assertSame(EntityTags::aggregateTag('publication', $event->id, '2'), $saved->getEtag());
    }

    public function testClientPublicationUuidMakesDuplicateCreationConflictWithoutAllocatingAnotherIdentity(): void
    {
        $id = Identity::create();
        $body = json_encode([
            'creationId' => (string) $id,
            'publisher' => (string) $this->s->publisher,
            'type' => 'calendify.event',
            'locale' => 'en',
            'title' => 'Client UUID event',
            'slug' => 'client-id-event',
            'payload' => ['schema' => 'urn:calendify:payload:content-event:1', 'data' => new stdClass()],
            'visibility' => 'public',
            'state' => 'published',
            'time' => ['shape' => 'date', 'startDate' => '2026-11-03'],
        ], JSON_THROW_ON_ERROR);
        $created = $this->request('POST', '/api/v1/entries', $body);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent() . ' ' . $this->failure);
        $result = json_decode((string) $created->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame((string) $id, $result['id']);
        self::assertSame('Client UUID event', $result['title']);
        self::assertSame(EntityTags::aggregateTag('publication', $id, '1'), $created->getEtag());
        self::assertSame(409, $this->request('POST', '/api/v1/entries', $body)->getStatusCode());
        self::assertSame(1, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testAccountPublisherAndMediaSparseWritesReturnTheirNextAggregateConditions(): void
    {
        $accountPath = '/api/v1/accounts/' . $this->s->owner->id;
        $account = $this->request('GET', $accountPath);
        self::assertSame(200, $account->getStatusCode(), (string) $account->getContent());
        $saved = $this->request('PATCH', $accountPath, '{"displayName":"Saved through REST"}', $account->getEtag());
        self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
        self::assertSame(['id', 'version', 'warnings'],
            array_keys(json_decode((string) $saved->getContent(), true, flags: JSON_THROW_ON_ERROR)));
        self::assertSame(
            'Saved through REST',
            json_decode(
                (string) $this
                    ->request('GET', $accountPath)->getContent(),
                true,
                flags: JSON_THROW_ON_ERROR,
            )['displayName'],
        );
        self::assertNotSame($account->getEtag(), $saved->getEtag());
        $path = '/api/v1/accounts/' . $this->s->publisher;
        $publisher = $this->request('GET', $path);
        $saved = $this->request(
            'PATCH',
            $path,
            '<request><biography>XML biography</biography></request>',
            $publisher->getEtag(),
            'application/xml',
        );
        self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
        self::assertStringNotContainsString('<biography>', (string) $saved->getContent());
        self::assertStringContainsString(
            '<biography>XML biography</biography>',
            (string) $this
                ->request('GET', $path, mime: 'application/xml')->getContent(),
        );
        self::assertSame(EntityTags::aggregateTag('account', $this->s->publisher, '2'), $saved->getEtag());
        $id = Identity::create();
        $upload = $this->request(
            'POST',
            '/api/v1/media/assets',
            json_encode(
                [
                    'request' => (string) $id,
                    'base64' => base64_encode(SyntheticImages::png()),
                    'rights' => ['status' => 'unreviewed'],
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
        self::assertSame(201, $upload->getStatusCode(), (string) $upload->getContent());
        self::assertSame(
            (string) $id,
            json_decode((string) $upload->getContent(), true, flags: JSON_THROW_ON_ERROR)['id'],
        );
        $path = '/api/v1/media/assets/' . $id;
        $changed = $this->request(
            'PATCH',
            $path,
            '{"rights":{"status":"restricted"},"text":{"locale":"en","caption":"Grouped caption"}}',
            $upload->getEtag(),
        );
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getContent());
        self::assertSame(EntityTags::aggregateTag('media', $id, '3'), $changed->getEtag());
        self::assertSame($path, $changed->headers->get('Content-Location'));
        $cleared = $this->request('PATCH', $path . '?locale=en', '{"text":null}', $changed->getEtag());
        self::assertSame(200, $cleared->getStatusCode(), (string) $cleared->getContent());
        $text = $this->request('GET', $path . '/text?locale=en');
        self::assertNull(json_decode((string) $text->getContent(), true, flags: JSON_THROW_ON_ERROR)['caption']);
        self::assertSame(204, $this->request('DELETE', $path, '', $cleared->getEtag())->getStatusCode());
    }

    public function testOmissionNullAndInvalidCoupledMembersRespectTheTypedContract(): void
    {
        $event = $this->s->event();
        $path = '/api/v1/entries/' . $event->id;
        $saved = $this->request(
            'PATCH',
            $path,
            '{"summary":"Retain me","body":"Retain body"}',
            EntityTags::aggregateTag('publication', $event->id, '1'),
        );
        self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
        $omitted = $this->request('PATCH', $path, '{}', $saved->getEtag());
        self::assertSame(200, $omitted->getStatusCode(), (string) $omitted->getContent());
        self::assertSame($saved->getEtag(), $omitted->getEtag());
        self::assertSame(
            'Retain me',
            json_decode((string) $omitted->getContent(), true, flags: JSON_THROW_ON_ERROR)['summary'],
        );
        $cleared = $this->request(
            'PATCH',
            $path,
            '{"summary":null,"body":null,"categories":null,"people":null,"relations":null,"website":null,"mainCollection":null}',
            $omitted->getEtag(),
        );
        self::assertSame(200, $cleared->getStatusCode(), (string) $cleared->getContent());
        $view = json_decode((string) $cleared->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($view['summary']);
        self::assertNull($view['body']);
        self::assertSame('Invented event', $view['title']);
        $version = $this->s->version($event->id);
        foreach (
            [
                ['title' => 'Must roll back', 'timeSeries' => (string) Identity::create()],
                [
                    'title' => 'Must roll back',
                    'location' => ['label' => 'Inline'],
                    'locationId' => (string) Identity::create(),
                ],
            ] as $invalid
        ) {
            $response = $this->request('PATCH', $path, json_encode($invalid, JSON_THROW_ON_ERROR), $cleared->getEtag());
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame($version, $this->s->version($event->id));
        }
        $calendar = $this->s->calendar();
        $invalid = $this->request(
            'PATCH',
            '/api/v1/collections/' . $calendar->id,
            '{"title":"Must roll back","time":{"shape":"date","startDate":"2026-11-20"}}',
            EntityTags::aggregateTag('publication', $calendar->id, $calendar->version),
        );
        self::assertSame(422, $invalid->getStatusCode(), (string) $invalid->getContent());
        self::assertSame($calendar->version, $this->s->version($calendar->id));
    }

    public function testCataloguePatchUsesTypedCompleteDetailsAndOneAggregateCondition(): void
    {
        $services = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $category = $services
            ->categories()->create(
                $this->s->owner,
                $this->s->publisher,
                new CategoryDetails('original', 'Original', ['de' => 'Original DE']),
            );
        $location = $services
            ->locations()->create(
                $this->s->owner,
                $this->s->publisher,
                new LocationDetails('Original hall', city: 'Old city'),
            );
        $person = $services
            ->people()->create(
                $this->s->owner,
                $this->s->publisher,
                new PersonDetails('Original person', 'Old biography'),
            );
        foreach (
            [
                ['categories', 'category', $category->id, ['details' => ['key' => 'replaced', 'label' => 'Replaced']]],
                ['locations', 'location', $location->id, ['address' => ['label' => 'Replaced hall']]],
                ['people', 'person', $person->id, ['details' => ['displayName' => 'Replaced person']]],
            ] as [$route, $kind, $id, $body]
        ) {
            $path = '/api/v1/' . $route . '/' . $id;
            $saved = $this->request(
                'PATCH',
                $path,
                json_encode($body, JSON_THROW_ON_ERROR),
                EntityTags::aggregateTag($kind, $id, '1'),
            );
            self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
            self::assertSame(EntityTags::aggregateTag($kind, $id, '2'), $saved->getEtag());
            self::assertSame(
                412,
                $this
                    ->request(
                        'PATCH',
                        $path,
                        json_encode($body, JSON_THROW_ON_ERROR),
                        EntityTags::aggregateTag($kind, $id, '1'),
                    )->getStatusCode(),
            );
        }
        self::assertSame([], $services->categories()->editing($this->s->owner, $category->id)->details->labels);
        self::assertSame('', $services->locations()->editing($this->s->owner, $location->id)->details->city);
        self::assertNull($services->people()->editing($this->s->owner, $person->id)->details->biography);
    }

    public function testOwnedCatalogueJsonAndXmlExposeCappedNumberedResultMetadata(): void
    {
        $this->kernel = new AggregateApiKernel($this->directory, FixturePolicies::roles($this->s->connection), 3);
        for ($i = 0; $i < 5; ++$i) {
            $this->s->event('owned-' . $i);
        }
        $path = '/api/v1/catalogue?personal=owned&kind=content&sort=date&limit=2&page=2';
        $json = $this->request('GET', $path);
        self::assertSame(200, $json->getStatusCode(), (string) $json->getContent());
        $data = json_decode((string) $json->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(3, $data['total']);
        self::assertTrue($data['totalIsLowerBound']);
        self::assertSame(3, $data['totalCap']);
        self::assertSame(2, $data['page']);
        self::assertCount(2, $data['items']);
        $third = $this->request('GET', str_replace('page=2', 'page=3', $path));
        self::assertSame(200, $third->getStatusCode(), (string) $third->getContent());
        self::assertCount(1, json_decode((string) $third->getContent(), true, flags: JSON_THROW_ON_ERROR)['items']);
        $xml = $this->request('GET', $path, mime: 'application/xml');
        self::assertSame(200, $xml->getStatusCode(), (string) $xml->getContent());
        $document = new DOMDocument();
        self::assertTrue($document->loadXML((string) $xml->getContent()));
        $xpath = new DOMXPath($document);
        self::assertSame('3', $xpath->evaluate('string(/*/total)'));
        self::assertSame('3', $xpath->evaluate('string(/*/totalCap)'));
        self::assertSame('2', $xpath->evaluate('string(/*/page)'));
        self::assertContains($xpath->evaluate('string(/*/totalIsLowerBound)'), ['1', 'true']);
    }

    public function testDiscoveryJsonAndXmlNumberedPagesRemainAccessibleBeyondTheCappedTotal(): void
    {
        $this->kernel = new AggregateApiKernel($this->directory, FixturePolicies::roles($this->s->connection), 3);
        for ($index = 0; $index < 5; ++$index) {
            $this->s->calendar('discovery-' . $index);
        }
        $private = $this->s->calendar('discovery-hidden', 'private');
        $path = '/api/v1/discovery/new?limit=2&page=3';
        $json = $this->request('GET', $path, actor: $this->s->admin);
        self::assertSame(200, $json->getStatusCode(), (string) $json->getContent());
        $data = json_decode((string) $json->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(3, $data['page']);
        self::assertSame(3, $data['total']);
        self::assertSame(3, $data['totalCap']);
        self::assertTrue($data['totalIsLowerBound']);
        self::assertCount(1, $data['items']);
        self::assertNull($data['nextCursor']);
        self::assertStringNotContainsString((string) $private->id, (string) $json->getContent());
        $xml = $this->request('GET', $path, mime: 'application/xml', actor: $this->s->admin);
        self::assertSame(200, $xml->getStatusCode(), (string) $xml->getContent());
        $document = new DOMDocument();
        self::assertTrue($document->loadXML((string) $xml->getContent()));
        self::assertSame('3', (new DOMXPath($document))->evaluate('string(/*/page)'));
        self::assertStringContainsString($data['items'][0]['id'], (string) $xml->getContent());
        self::assertStringNotContainsString((string) $private->id, (string) $xml->getContent());
        self::assertSame(422, $this->request('GET', '/api/v1/discovery/new?page=2&cursor=opaque')->getStatusCode());
    }

    public function testConditionalReadsDistinguishJsonXmlAndLocaleRepresentations(): void
    {
        $event = $this->s->event();
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $api->entries->update(
            $this->s->owner,
            $event->id,
            '1',
            EntryPatch::in('de')->withTitle('Erfundene Übersetzung'),
        );
        $path = '/api/v1/entries/' . $event->id;
        $json = $this->request('GET', $path . '?locale=en');
        self::assertSame(200, $json->getStatusCode());
        $xml = $this->request(
            'GET',
            $path . '?locale=en',
            mime: 'application/xml',
            headers: ['If-None-Match' => (string) $json->getEtag()],
        );
        self::assertSame(200, $xml->getStatusCode(), 'JSON and XML have different representation bytes.');
        self::assertNotSame($json->getEtag(), $xml->getEtag());
        $german = $this->request('GET', $path . '?locale=de', headers: ['If-None-Match' => (string) $json->getEtag()]);
        self::assertSame(200, $german->getStatusCode());
        self::assertSame(
            'Erfundene Übersetzung',
            json_decode((string) $german->getContent(), true, flags: JSON_THROW_ON_ERROR)['title'],
        );
        self::assertSame(
            304,
            $this
                ->request('GET', $path . '?locale=de', headers: ['If-None-Match' => (string) $german->getEtag()])
                ->getStatusCode(),
        );
    }

    public function testConditionalReadReflectsSharedLocationCorrectionWithoutAnEntryWrite(): void
    {
        $event = $this->s->event();
        $factory = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $place = $factory
            ->locations()->create($this->s->owner, $this->s->publisher, new LocationDetails('Original shared hall'));
        $api = $factory->resources();
        $api->entries->update($this->s->owner, $event->id, '1', EntryPatch::in('en')->withExistingLocation($place->id));
        $path = '/api/v1/entries/' . $event->id;
        $before = $this->request('GET', $path);
        self::assertSame(200, $before->getStatusCode());
        self::assertStringContainsString('Original shared hall', (string) $before->getContent());
        $factory->locations()->update($this->s->owner, $place->id, '1', new LocationDetails('Corrected shared hall'));
        self::assertSame('2', $this->s->version($event->id));
        $after = $this->request('GET', $path, headers: ['If-None-Match' => (string) $before->getEtag()]);
        self::assertSame(
            200,
            $after->getStatusCode(),
            'The shared location changes without changing the entry aggregate.',
        );
        self::assertStringContainsString('Corrected shared hall', (string) $after->getContent());
        self::assertStringNotContainsString('Original shared hall', (string) $after->getContent());
        self::assertNotSame($before->getEtag(), $after->getEtag());
        // Only the entry's aggregate revision guards a write; a shared-master correction adds no hidden condition.
        $saved = $this->request(
            'PATCH',
            $path,
            '{"title":"Edit after shared location correction"}',
            $before->getEtag(),
        );
        self::assertSame(200, $saved->getStatusCode(), $this->failure . ' ' . (string) $saved->getContent());
        self::assertSame(EntityTags::aggregateTag('publication', $event->id, '3'), $saved->getEtag());
        self::assertSame(412, $this->request('PATCH', $path, '{"title":"Stale"}', $after->getEtag())->getStatusCode());
        $current = $this->request('GET', $path);
        self::assertSame(204, $this->request('DELETE', $path, '', $current->getEtag())->getStatusCode());
        self::assertSame(404, $this->request('GET', $path)->getStatusCode());
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->directory = sys_get_temp_dir() . '/calendify-test-rest-' . bin2hex(random_bytes(8));
        $this->kernel = new AggregateApiKernel($this->directory, FixturePolicies::roles($this->s->connection));
    }

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        if (isset($this->s)) {
            $this->s->connection->close();
        }
        if (isset($this->directory)) {
            (new Filesystem())->remove($this->directory);
        }
    }
}
