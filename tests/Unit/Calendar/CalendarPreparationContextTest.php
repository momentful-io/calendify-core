<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarPreparationContextTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string}> */
    public static function invalidTransitions(): iterable
    {
        yield 'unbound begin' => [['begin'], 'reader.context_not_bound'];
        yield 'unbound resume' => [['resume'], 'reader.context_not_bound'];
        yield 'finish without begin' => [['bind', 'finish'], 'reader.preparation_state'];
        yield 'nested begin' => [['bind', 'begin', 'begin'], 'reader.preparation_state'];
        yield 'resume during source' => [['bind', 'begin', 'resume'], 'reader.preparation_state'];
        yield 'incomplete digest' => [['bind', 'begin', 'digest'], 'reader.preparation_incomplete'];
        yield 'repeated finish' => [['bind', 'begin', 'finish', 'finish'], 'reader.preparation_state'];
        yield 'begin after finish' => [['bind', 'begin', 'finish', 'begin'], 'reader.preparation_state'];
        yield 'resume after finish' => [['bind', 'begin', 'finish', 'resume'], 'reader.preparation_state'];
        yield 'rebind during source' => [['bind', 'begin', 'bind'], 'reader.preparation_state'];
        yield 'rebind after finish' => [['bind', 'begin', 'finish', 'bind'], 'reader.preparation_state'];
        yield 'begin after resume' => [['bind', 'resume', 'begin'], 'reader.preparation_state'];
        yield 'repeated resume' => [['bind', 'resume', 'resume'], 'reader.preparation_state'];
        yield 'finish after resume' => [['bind', 'resume', 'finish'], 'reader.preparation_state'];
    }

    /** @return iterable<string, array{int}> */
    public static function invalidLengths(): iterable
    {
        foreach ([0, 31, 33, 64] as $length) {
            yield (string) $length => [$length];
        }
    }

    public function testFreshAndResumedPreparationMatchIndependentVersionedFraming(): void
    {
        $prefix = "[\"actor\",[null,null,null,null,null,[]]]\n[\"root\",[\"A\"]]\n";
        $source = "[\"rules\",[\"one\",\"two\"]]\n";
        $query = "[\"query\",[\"2026-11-01\",15]]\n";
        $expectedSource = hash('sha256', $prefix . $source, true);
        $expected = hash('sha256', $prefix . "\0" . pack('N', 18) . 'read-preparation/1' . $expectedSource . $query);
        $fresh = $this->prefix();
        $fresh->beginPreparation();
        $fresh->append('rules', ['one', 'two']);
        self::assertSame($expectedSource, $fresh->finishPreparation());
        $fresh->append('query', ['2026-11-01', 15]);
        $resumed = $this->prefix();
        $resumed->resumePreparation($expectedSource);
        $resumed->append('query', ['2026-11-01', 15]);
        self::assertSame($expected, $fresh->digest());
        self::assertSame($expected, $resumed->digest());
    }

    private function prefix(?AuthenticatedAccount $actor = null, string $root = 'A'): CalendarReadContext
    {
        $context = new CalendarReadContext(
            new OccurrenceMetadataQueries($this->createStub(Connection::class)),
            compact: true,
        );
        $context->bind($actor, null === $actor ? null : new AccountAuthority('7'));
        $context->append('root', [$root]);

        return $context;
    }

    public function testResumedSourceCannotReplaceTheLiveActorOrRootPrefix(): void
    {
        $guard = hash('sha256', 'previously validated source', true);
        $digests = [];
        $one = Identity::fromString('00000000-0000-4000-8000-000000000001');
        $two = Identity::fromString('00000000-0000-4000-8000-000000000002');
        foreach (
            [
                $this->prefix(),
                $this->prefix(root: 'B'),
                $this->prefix(actor: new AuthenticatedAccount($one, '1')),
                $this->prefix(actor: new AuthenticatedAccount($one, '2')),
                $this->prefix(actor: new AuthenticatedAccount($two, '1')),
            ] as $context
        ) {
            $context->resumePreparation($guard);
            $digests[] = $context->digest();
        }
        self::assertCount(5, array_unique($digests));
    }

    public function testChangedSourceRestartsWhileExactRestorationRecoversTheDigest(): void
    {
        $digests = [];
        foreach (['original', 'changed', 'original'] as $value) {
            $context = $this->prefix();
            $context->beginPreparation();
            $context->append('required-source', [$value]);
            $context->finishPreparation();
            $digests[] = $context->digest();
        }
        self::assertNotSame($digests[0], $digests[1]);
        self::assertSame($digests[0], $digests[2]);
    }

    /** @param list<string> $operations */
    #[DataProvider('invalidTransitions')]
    public function testUnboundIncompleteAndRepeatedTransitionsRefuse(array $operations, string $error): void
    {
        $context = new CalendarReadContext(
            new OccurrenceMetadataQueries($this->createStub(Connection::class)),
            compact: true,
        );
        $this->expectExceptionMessage($error);
        foreach ($operations as $operation) {
            match ($operation) {
                'bind' => $context->bind(null, null),
                'begin' => $context->beginPreparation(),
                'finish' => $context->finishPreparation(),
                'resume' => $context->resumePreparation(str_repeat('x', 32)),
                'digest' => $context->digest(),
                default => throw new LogicException('test.invalid_transition'),
            };
        }
    }

    #[DataProvider('invalidLengths')]
    public function testMalformedDigestRefusesBeforeChangingContextOrByteCharges(int $length): void
    {
        $context = $this->prefix();
        $before = $context->digest();
        try {
            $context->resumePreparation(str_repeat('x', $length));
            self::fail('A preparation proof has exactly32 bytes.');
        } catch (LogicException $failure) {
            self::assertSame('reader.invalid_context_guard', $failure->getMessage());
        }
        self::assertSame($before, $context->digest());
        $context->resumePreparation(str_repeat('x', 32));
        self::assertNotSame($before, $context->digest());
    }

    public function testMetadataPublisherScopeAndAuthoritySurviveTheCheckpoint(): void
    {
        $id = Identity::fromString('00000000-0000-4000-8000-000000000001');
        $authority = new AccountAuthority('7');
        $context = new CalendarReadContext(
            new OccurrenceMetadataQueries($this->createStub(Connection::class)),
            compact: true,
        );
        $context->bind(new AuthenticatedAccount($id, '1'), $authority);
        $row = [
            'id' => '1',
            'public_uuid' => $id->bytes(),
            'publisher_id' => '2',
            'kind' => 'content',
            'type_key' => 'calendify.event',
            'state' => 'published',
            'visibility' => 'public',
            'moderation_state' => 'clear',
            'version' => '1',
            'access_version' => '1',
            'default_locale' => 'en',
            'canonical_schedule_id' => null,
            'context_content_id' => null,
            'event_status' => 'scheduled',
            'spoken_locale' => null,
        ];
        $context->publication($row, true);
        $metadata = $context->metadata($id);
        $context->beginPreparation();
        $context->append('complete-source', ['current']);
        $context->finishPreparation();
        self::assertSame($authority, $context->authority());
        self::assertSame($metadata, $context->metadata($id));
        self::assertSame(['2'], $context->publishers());
        $this->expectExceptionMessage('reader.unauthorized_hydration');
        $context->metadata(Identity::fromString('00000000-0000-4000-8000-000000000002'));
    }
}
