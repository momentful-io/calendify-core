<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Patch;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\AccountRevision;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\DeletionApiInterface;
use Calendify\Core\Api\Publishing\Dto\DeletionResult;
use Calendify\Core\Api\Publishing\Dto\Entry;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Api\Publishing\PublicationStateApiInterface;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Temporal\SeriesOccurrencesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\AccountPatchInput;
use Calendify\Core\Module\Accounts\Http\Resource\AccountProfileResource;
use Calendify\Core\Module\Accounts\Http\Security\ApiPrincipal;
use Calendify\Core\Module\Accounts\Http\State\AccountProfileState;
use Calendify\Core\Module\Publishing\Http\Resource\EntryPatchInput as AuthoredPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Module\Publishing\Http\State\AuthoredPatchProcessor;
use Calendify\Core\Module\Publishing\Http\State\PublicationDeletionProcessor;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\ApiErrors;
use Calendify\Core\Shared\Http\ApiResponse;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\Problems;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;
use Calendify\Core\Shared\Http\WriteState;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class AggregateHttpTest extends TestCase
{
    public function testSuccessfulMutationReturnsNextTagAndCanonicalLocationWithoutRecheckingOldCondition(): void
    {
        $id = Identity::create();
        $request = Request::create('/api/v1/entries/' . $id, 'PATCH');
        $request->headers->set('If-Match', EntityTags::aggregateTag('publication', $id, '6'));
        $request->attributes->set('_calendify_write_etag', EntityTags::aggregateTag('publication', $id, '7'));
        $request->attributes->set('_calendify_content_location', '/api/v1/entries/' . $id);
        $context = $this->context($request);
        $response = new Response('{"version":"7"}', 200, ['Content-Type' => 'application/json']);
        (new ApiResponse($context, new NullLogger()))->finish(
            new ResponseEvent(
                $this->createStub(HttpKernelInterface::class),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                $response,
            ),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(EntityTags::aggregateTag('publication', $id, '7'), $response->getEtag());
        self::assertSame('/api/v1/entries/' . $id, $response->headers->get('Content-Location'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control') ?? '');
    }

    private function context(Request $request, ?AuthenticatedAccount $actor = null): ApiContext
    {
        $request->attributes->set('_api_resource_class', EntryResource::class);
        $requests = new RequestStack();
        $requests->push($request);
        $tokens = new TokenStorage();
        if (null !== $actor) {
            $tokens->setToken(new PostAuthenticationToken(new ApiPrincipal($actor), 'api', ['ROLE_CORE_CLIENT']));
        }
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls
            ->method('generate')->willReturnCallback(
                static fn(string $name, array $parameters): string => match ($name) {
                    'calendify_account_settings' => '/api/v1/account/settings',
                    'calendify_account_profile' => '/api/v1/accounts/' . $parameters['id'],
                    default => '/api/v1/entries/' . $parameters['id'],
                },
            );

        return new ApiContext(requests: $requests, tokens: $tokens, enabled: true, urls: $urls);
    }

    public function testPatchPassesSuppliedVersionDirectlyToCoreAndBlindResponseContainsOnlySafeState(): void
    {
        $result = $this->patch(false);
        self::assertInstanceOf(WriteAcknowledgement::class, $result);
        self::assertSame(['id', 'version', 'warnings'], array_keys(get_object_vars($result)));
        self::assertSame('2', $result->version);
    }

    private function patch(bool $readable): EntryResource|WriteAcknowledgement
    {
        $id = Identity::create();
        $actor = new AuthenticatedAccount(Identity::create(), '1');
        $request = Request::create('/api/v1/entries/' . $id, 'PATCH');
        $request->setRequestFormat('json');
        $request->headers->set('If-Match', EntityTags::aggregateTag('publication', $id, '1'));
        $context = $this->context($request, $actor);
        $entries = $this->createMock(EntryApiInterface::class);
        $entries->expects(self::never())->method('currentVersion');
        $entries
            ->expects(self::once())->method('update')->with(
                $actor,
                $id,
                '1',
                self::callback(static fn($patch): bool => ['title' => 'Synthetic saved title'] === $patch->values()),
            )->willReturn(new PublicationRevision($id, '2'));
        $view = $readable ? new Entry(
            $id,
            PublicationKind::Entry,
            'calendify.event',
            '2',
            'Synthetic saved title',
            null,
            null,
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            true,
            [],
        ) : null;
        $entries->expects(self::once())->method('get')->with($actor, $id, 'en')->willReturn($view);
        $api = $this->api($entries);
        $input = new AuthoredPatchInput();
        $input->title = 'Synthetic saved title';
        $result = (new AuthoredPatchProcessor($api, $context, new WriteState($context)))->process(
            $input,
            new Patch(class: EntryResource::class, name: 'calendify_entry_update'),
            ['id' => (string) $id],
        );
        self::assertSame(
            EntityTags::aggregateTag('publication', $id, '2'),
            $request->attributes->get('_calendify_write_etag'),
        );
        self::assertSame('/api/v1/entries/' . $id, $request->attributes->get('_calendify_content_location'));
        self::assertTrue($result instanceof EntryResource || $result instanceof WriteAcknowledgement);

        return $result;
    }

    private function api(EntryApiInterface $entries): CalendifyApi
    {
        return new CalendifyApi(
            publications: $this->createStub(PublicationStateApiInterface::class),
            collections: $this->createStub(CollectionApiInterface::class), entries: $entries,
            deletions: $this->createStub(DeletionApiInterface::class),
            accounts: $this->createStub(AccountApiInterface::class), editorial: $this->createStub(
                EditorialWorkspaceInterface::class,
            ), series: $this->createStub(SeriesOccurrencesInterface::class),
        );
    }

    public function testPatchReturnsTheCurrentlyAdmittedRepresentationAndNewAggregateTag(): void
    {
        $result = $this->patch(true);
        self::assertInstanceOf(EntryResource::class, $result);
        self::assertSame('Synthetic saved title', $result->title);
        self::assertSame('2', $result->version);
    }

    public function testBodylessDeletePassesOnlyTheAggregateConditionToCore(): void
    {
        $id = Identity::create();
        $actor = new AuthenticatedAccount(Identity::create(), '1');
        $request = Request::create('/api/v1/entries/' . $id, 'DELETE');
        $request->headers->set('If-Match', EntityTags::aggregateTag('publication', $id, '7'));
        $entries = $this->createMock(EntryApiInterface::class);
        $entries
            ->expects(self::once())->method('deleteOne')->with($actor, $id, '7')->willReturn(
                new DeletionResult([(string) $id]),
            );
        $entries->expects(self::never())->method('currentVersion');
        $context = $this->context($request, $actor);
        $processor = new PublicationDeletionProcessor(
            $this->createStub(DeletionApiInterface::class),
            $context,
            $this->api($entries),
        );
        self::assertNull($processor->process(null, new Delete(class: EntryResource::class), ['id' => (string) $id]));
    }

    public function testDeleteRejectsAClientBodyBeforeInvokingCore(): void
    {
        $id = Identity::create();
        $request = Request::create('/api/v1/entries/' . $id, 'DELETE', content: '{}');
        $entries = $this->createMock(EntryApiInterface::class);
        $entries->expects(self::never())->method('deleteOne');
        $processor = new PublicationDeletionProcessor(
            $this->createStub(DeletionApiInterface::class),
            $this->context($request),
            $this->api($entries),
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('request.invalid');
        $processor->process(null, new Delete(class: EntryResource::class), ['id' => (string) $id]);
    }

    public function testAccountPatchUsesOneCoreUpdateWithoutASettingsPreRead(): void
    {
        $actor = new AuthenticatedAccount(Identity::create(), '1');
        $request = Request::create('/api/v1/accounts/' . $actor->id, 'PATCH');
        $request->headers->set('If-Match', EntityTags::aggregateTag('account', $actor->id, '7'));
        $context = $this->context($request, $actor);
        $accounts = $this->createMock(AccountApiInterface::class);
        $accounts->expects(self::never())->method('settings');
        $saved = new AccountRevision($actor->id, '8');
        $accounts
            ->expects(self::once())->method('update')->with(
                $actor,
                $actor->id,
                '7',
                AccountPatch::empty()->withDisplayName('Changed name'),
            )->willReturn($saved);
        $input = new AccountPatchInput();
        $input->displayName = 'Changed name';
        $result = (new AccountProfileState($accounts, $context, new WriteState($context)))->process(
            $input,
            new Patch(),
            ['id' => (string) $actor->id],
        );
        self::assertSame('8', $result->version);
        self::assertSame(
            EntityTags::aggregateTag('account', $actor->id, '8'),
            $request->attributes->get('_calendify_write_etag'),
        );
        self::assertSame('/api/v1/accounts/' . $actor->id, $request->attributes->get('_calendify_content_location'));
    }

    public function testAccountPatchUsesSuppliedRevisionAndReturnsSafeBlindAcknowledgement(): void
    {
        $id = Identity::create();
        $actor = new AuthenticatedAccount(Identity::create(), '1');
        $request = Request::create('/api/v1/accounts/' . $id, 'PATCH');
        $request->headers->set('If-Match', EntityTags::aggregateTag('account', $id, '5'));
        $context = $this->context($request, $actor);
        $accounts = $this->createMock(AccountApiInterface::class);
        $accounts->expects(self::never())->method('currentVersion');
        $accounts
            ->expects(self::once())->method('update')->with($actor, $id, '5', AccountPatch::empty()->withoutWebsite())
            ->willReturn(new AccountRevision($id, '6'));
        $accounts->expects(self::never())->method('profile');
        $input = new AccountPatchInput();
        $input->website = null;
        $result = (new AccountProfileState($accounts, $context, new WriteState($context)))->process(
            $input,
            new Patch(class: AccountProfileResource::class),
            ['id' => (string) $id],
        );
        self::assertInstanceOf(WriteAcknowledgement::class, $result);
        self::assertSame('6', $result->version);
        self::assertSame(
            EntityTags::aggregateTag('account', $id, '6'),
            $request->attributes->get('_calendify_write_etag'),
        );
    }

    public function testPermissionProblemNamesOnlyClosedFieldsWithoutValues(): void
    {
        $request = Request::create('/api/v1/entries/example', 'PATCH');
        $failure = (new AuthorizationDenied(null, 'event.categories.edit'))->forFields(['categories']);
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $failure,
        );
        (new ApiErrors($this->context($request), new Problems()))->respond($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['categories'], $body['fields']);
        self::assertSame('access.denied', $body['code']);
        self::assertArrayNotHasKey('action', $body);
    }
}
