<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\IdentityAccess\Dto\AccountRevision;
use Calendify\Core\Api\IdentityAccess\Dto\AccountSettings;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\AccountSettingsPreconditions;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class EntityTagsTest extends TestCase
{
    /** @return iterable<string, array{?string, int}> */
    public static function invalidHeaders(): iterable
    {
        $tag = EntityTags::tag(self::state('8'));
        yield 'missing' => [null, 428];
        yield 'empty' => ['', 400];
        yield 'unterminated' => ['"unterminated', 400];
        yield 'invalid wildcard list' => ['*, ' . $tag, 400];
        yield 'bare old version' => ['"8"', 412];
        yield 'weak' => ['W/' . $tag, 412];
        yield 'other resource' => [str_replace('000000000001', '000000000002', $tag), 412];
        yield 'other aggregate kind' => [str_replace('.publication.', '.account.', $tag), 412];
        yield 'older field tag' => ['"calendify-edit-v1.title.00000000-0000-4000-8000-000000000001.8.json"', 412];
        yield 'wildcard' => ['*', 412];
        yield 'zero' => [str_replace('.8"', '.0"', $tag), 412];
        yield 'noncanonical' => [str_replace('.8"', '.08"', $tag), 412];
        yield 'too many tags' => [implode(',', array_fill(0, 17, $tag)), 431];
        yield 'too many bytes' => ['"' . str_repeat('x', 4096) . '"', 431];
        $read = EntityTags::readTag($tag, 'application/json', '{}');
        yield 'weak read token' => ['W/' . $read, 412];
        yield 'read token for another identity' => [str_replace('000000000001', '000000000002', $read), 412];
        yield 'read token for another kind' => [str_replace('.publication.', '.account.', $read), 412];
        yield 'two read tokens' => [$read . ', ' . $read, 412];
        yield 'malformed read digest' => [str_replace('.read.', '.read.invalid', $read), 412];
    }

    public function testFieldsFormatsAndWarningMetadataUseOneAggregateRevision(): void
    {
        $state = self::state('8');
        $tag = EntityTags::tag($state);
        self::assertSame('"calendify-aggregate.publication.00000000-0000-4000-8000-000000000001.8"', $tag);
        self::assertSame(
            $tag,
            EntityTags::tag(new PublicationRevision($state->id, '8', ['relation.time_order_changed'])),
        );
        self::assertSame(1, (new ReflectionMethod(EntityTags::class, 'tag'))->getNumberOfParameters());
    }

    private static function state(string $version): PublicationRevision
    {
        return new PublicationRevision(Identity::fromString('00000000-0000-4000-8000-000000000001'), $version);
    }

    public function testAccountFieldsShareARevisionAndCannotSupplyAPublicationCondition(): void
    {
        $state = new AccountRevision(self::state('8')->id, '8');
        $tag = EntityTags::tag($state);
        self::assertSame($tag, EntityTags::tag($state));
        self::assertSame('8', EntityTags::expectedVersion($tag, 'account', $state->id));
        $this->expectExceptionMessage('write.precondition_failed');
        EntityTags::expectedVersion($tag, 'publication', $state->id);
    }

    public function testStaleTagPreservesTheRevisionForCoreCas(): void
    {
        $tag = EntityTags::tag(self::state('7'));
        self::assertSame('7', EntityTags::expectedVersion($tag, 'publication', self::state('8')->id));
        $large = '18446744073709551615';
        self::assertSame(
            $large,
            EntityTags::expectedVersion(EntityTags::tag(self::state($large)), 'publication', self::state('8')->id),
        );
    }

    public function testReadTagsDistinguishChangedBytesAndNegotiatedContentType(): void
    {
        $aggregate = EntityTags::tag(self::state('8'));
        $read = EntityTags::readTag($aggregate, 'application/json', '{"title":"First"}');
        self::assertSame($read, EntityTags::readTag($aggregate, 'application/json', '{"title":"First"}'));
        self::assertNotSame($aggregate, $read);
        self::assertNotSame($read, EntityTags::readTag($aggregate, 'application/xml', '{"title":"First"}'));
        self::assertNotSame($read, EntityTags::readTag($aggregate, 'application/json', '{"title":"Changed"}'));
        self::assertNotSame(
            $read,
            EntityTags::readTag(EntityTags::tag(self::state('9')), 'application/json', '{"title":"First"}'),
        );
        self::assertStringNotContainsString('First', $read);
    }

    public function testReadPresentationDigestDoesNotAddASecondWritePrecondition(): void
    {
        $state = self::state('8');
        foreach (['Old shared hall', 'Corrected shared hall'] as $body) {
            $read = EntityTags::readTag(EntityTags::tag($state), 'application/json', $body);
            self::assertSame('8', EntityTags::expectedVersion($read, 'publication', $state->id));
        }
        $large = self::state('18446744073709551615');
        self::assertSame(
            $large->version,
            EntityTags::expectedVersion(
                EntityTags::readTag(EntityTags::tag($large), 'application/xml', '<ack/>'),
                'publication',
                $large->id,
            ),
        );
    }

    public function testStrongAndWeakComparisonKeepQuotedCommasIntact(): void
    {
        self::assertTrue(EntityTags::matches('"opaque,comma", "current"', '"current"'));
        self::assertFalse(EntityTags::matches('W/"current"', '"current"'));
        self::assertTrue(EntityTags::matches('W/"current"', '"current"', true));
        self::assertTrue(EntityTags::matches('*', '"current"'));
        self::assertFalse(EntityTags::matches('"opaque,comma"', '"current"', true));
    }

    #[DataProvider('invalidHeaders')]
    public function testUnusablePreconditionsRefuseWithoutInventingAVersion(?string $header, int $status): void
    {
        try {
            EntityTags::expectedVersion($header, 'publication', self::state('8')->id);
            self::fail('An unusable precondition supplied a version.');
        } catch (HttpException $failure) {
            self::assertSame($status, $failure->getStatusCode());
        }
    }

    public function testAccountAggregateConditionDependsOnlyOnIdentityAndRevision(): void
    {
        $request = Request::create('/api/v1/account/settings');
        $request->setRequestFormat('json');
        $requests = new RequestStack();
        $requests->push($request);
        $context = new ApiContext(
            requests: $requests,
            tokens: $this->createStub(TokenStorageInterface::class), enabled: true,
            urls: $this->createStub(UrlGeneratorInterface::class),
        );
        $state = new AccountSettingsPreconditions($context);
        $id = self::state('8')->id;
        $privateText = 'Invented private settings sentinel';
        $preferences = new AccountPreferences();
        $visible = new AccountSettings($id, '8', '', 'public', $preferences, biography: $privateText);
        $hidden = new AccountSettings($id, '8', '', 'public', $preferences, biography: 'Other biography');
        $cleared = new AccountSettings($id, '8', '', 'public', $preferences);
        self::assertSame($state->tag($visible), $state->tag($hidden));
        self::assertSame($state->tag($hidden), $state->tag($cleared));
        self::assertStringNotContainsString($privateText, $state->tag($hidden));
        $request->headers->set('If-Match', $state->tag($visible));
        self::assertSame('8', $state->versionFor($id));
        $request->headers->set('If-Match', EntityTags::aggregateTag('account', $id, '7'));
        self::assertSame(
            '7',
            $state->versionFor($id),
            'Stale aggregate revision is passed to the Core locked comparison.',
        );
        $request->headers->set('If-Match', EntityTags::aggregateTag('account', Identity::create(), '8'));
        try {
            $state->versionFor($id);
            self::fail('Wrong aggregate identity');
        } catch (HttpException $failure) {
            self::assertSame(412, $failure->getStatusCode());
        }
    }
}
