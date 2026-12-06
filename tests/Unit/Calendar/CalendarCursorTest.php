<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Time\ViewerOrder;
use Closure;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CalendarCursorTest extends TestCase
{
    private MockClock $clock;
    private SignedReadCursor $cursor;
    private OccurrenceOrderKey $key;

    /** @return iterable<string, array{string}> */
    public static function mutations(): iterable
    {
        foreach (
            [
                'type',
                'external key',
                'issuer',
                'audience',
                'future',
                'overlong',
                'version',
                'old policy',
                'context',
                'integer seconds',
                'noncanonical seconds',
                'microseconds',
                'invalid date',
                'digest',
                'identity',
                'extra field',
            ] as $mutation
        ) {
            yield $mutation => [$mutation];
        }
    }

    public function testOpaqueRoundTripKeepsExactFarFutureMicrosecondsAndPersonalIdentity(): void
    {
        $wire = $this->cursor->issue(str_repeat('a', 64), $this->key);
        $decoded = $this->cursor->decode($wire);
        self::assertSame(str_repeat('a', 64), $decoded->context);
        self::assertSame($this->key->position(), $decoded->after->position());
        self::assertSame('000001', $decoded->after->position()['microseconds']);
        self::assertSame(0, $this->key->compare($decoded->after));
        self::assertLessThan(4096, \strlen($wire));
    }

    public function testKnownVersionTwoPositionRetainsItsExactWireFields(): void
    {
        $position = [
            'seconds' => '0',
            'microseconds' => '000001',
            'date' => '1970-01-01',
            'key' => 'cc70761e4c426fde79673b6767d3411be0f2ba7bf2c1480cd6484b8047cbe5ee',
            'identity' => '["00000000-0000-4000-8000-000000000001",["00000000-0000-4000-8000-000000000002","unit"]]',
        ];
        $restored = OccurrenceOrderKey::fromPosition($position);
        self::assertSame($position, $restored->position());
        $target = SelectionTarget::occurrence(
            Identity::fromString('00000000-0000-4000-8000-000000000001'),
            Identity::fromString('00000000-0000-4000-8000-000000000002'),
            'unit',
        );
        $created = OccurrenceOrderKey::create(
            OccurrenceTime::utc('1970-01-01 00:00:00.000001', null),
            $target,
            new ViewerOrder(new DateTimeZone('UTC')),
        );
        self::assertSame($position, $created->position());
        self::assertSame(
            $position,
            $this->cursor->decode($this->cursor->issue(str_repeat('a', 64), $created))->after->position(),
        );
    }

    public function testProgrammeCursorCannotBeReusedAsAnOccurrenceCursor(): void
    {
        $position = [
            0,
            3,
            '09:30:00.000000',
            0,
            (string) Identity::create(),
            (string) Identity::create(),
            (string) Identity::create(),
        ];
        $wire = $this->cursor->issueProgramme(str_repeat('a', 64), $position);
        self::assertSame([str_repeat('a', 64), $position], $this->cursor->decodeProgramme($wire));
        $this->invalid(fn() => $this->cursor->decode($wire));
        $this->invalid(fn() => $this->cursor->decodeProgramme($this->cursor->issue(str_repeat('a', 64), $this->key)));
        $other = new SignedReadCursor($this->clock, str_repeat('different-synthetic-', 3));
        $this->invalid(fn() => $other->decodeProgramme($wire));
        $this->clock->sleep(900);
        $this->invalid(fn() => $this->cursor->decodeProgramme($wire));
    }

    private function invalid(Closure $operation): void
    {
        try {
            $operation();
            self::fail('Invalid cursor accepted.');
        } catch (DomainException $failure) {
            self::assertSame('cursor.invalid', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function testRankedRoundTripPreservesDefaultFiveFieldDateKeys(): void
    {
        self::assertCount(5, $this->key->position());
        $ranked = $this->key->withRank(123);
        $decoded = $this->cursor->decode($this->cursor->issue(str_repeat('a', 64), $ranked));
        self::assertSame($ranked->position(), $decoded->after->position());
        self::assertLessThan(0, $ranked->compare($this->key));
        self::assertCount(5, $ranked->withRank(0)->position());
        foreach ([null, -1, '01', '9223372036854775808'] as $invalid) {
            try {
                OccurrenceOrderKey::fromPosition($this->key->position() + ['rank' => $invalid]);
                self::fail('Rank must be a canonical nonnegative portable integer string.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('cursor.invalid', $failure->getMessage());
            }
        }
    }

    public function testExpiryAndDifferentSigningKeyRefuseWithoutChainedDiagnostics(): void
    {
        $wire = $this->cursor->issue(str_repeat('a', 64), $this->key);
        $other = new SignedReadCursor($this->clock, str_repeat('other-synthetic-', 4));
        $this->invalid(fn() => $other->decode($wire));
        $this->clock->sleep(900);
        $this->invalid(fn() => $this->cursor->decode($wire));
    }

    #[DataProvider('mutations')]
    public function testValidSignatureStillRequiresTheDedicatedProfileAndCanonicalPosition(string $mutation): void
    {
        $configuration = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText(str_repeat('synthetic-key-', 4)),
        );
        $now = $this->clock->now();
        $builder = $configuration
            ->builder()->withHeader('typ', 'calendify.cursor+jwt')->issuedBy('urn:calendify:cursor')->permittedFor(
                'calendify.calendar-page/1',
            )
            ->issuedAt($now)->canOnlyBeUsedAfter($now)->expiresAt($now->modify('+900 seconds'))
            ->withClaim('token_use', 'calendar_page')->withClaim('version', 2)->withClaim(
                'context',
                str_repeat('a', 64),
            )->withClaim('position', $this->key->position());
        $position = $this->key->position();
        $builder = match ($mutation) {
            'type' => $builder->withHeader('typ', 'at+jwt'),
            'external key' => $builder->withHeader('jku', 'https://example.invalid/key'),
            'issuer' => $builder->issuedBy('other'),
            'audience' => $builder->permittedFor('other')->withClaim('token_use', 'client_access'),
            'future' => $builder->canOnlyBeUsedAfter($now->modify('+1 second')),
            'overlong' => $builder->expiresAt($now->modify('+901 seconds')),
            'version' => $builder->withClaim('version', '2'),
            'old policy' => $builder->withClaim('version', 1),
            'context' => $builder->withClaim('context', 'not-a-digest'),
            'integer seconds' => $builder->withClaim('position', array_replace($position, ['seconds' => 1])),
            'noncanonical seconds' => $builder->withClaim('position', array_replace($position, ['seconds' => '01'])),
            'microseconds' => $builder->withClaim('position', array_replace($position, ['microseconds' => '1000000'])),
            'invalid date' => $builder->withClaim('position', array_replace($position, ['date' => '2026-02-30'])),
            'digest' => $builder->withClaim('position', array_replace($position, ['key' => str_repeat('b', 64)])),
            'identity' => $builder->withClaim('position', array_replace($position, ['identity' => '[]'])),
            'extra field' => $builder->withClaim('position', $position + ['extra' => 'untrusted']),
            default => throw new LogicException('test.unknown_mutation'),
        };
        $wire = $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();
        $this->invalid(fn() => $this->cursor->decode($wire));
    }

    public function testTamperedPayloadAndAlgorithmNoneAreRejectedAndKeyCannotBeSerialized(): void
    {
        $wire = $this->cursor->issue(str_repeat('a', 64), $this->key);
        $parts = explode('.', $wire);
        $encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        foreach (
            [
                '',
                str_repeat('x', 4097),
                'not.a.jwt',
                $parts[0] . '.' . $encode('{}') . '.' . $parts[2],
                $encode('{"typ":"calendify.cursor+jwt","alg":"none"}') . '.' . $parts[1] . '.' . $parts[2],
            ] as $invalid
        ) {
            $this->invalid(fn() => $this->cursor->decode($invalid));
        }
        ob_start();
        var_dump($this->cursor);
        self::assertStringNotContainsString('synthetic-key-', (string) ob_get_clean());
        $this->expectException(LogicException::class);
        serialize($this->cursor);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-10-27T12:00:00Z');
        $this->cursor = new SignedReadCursor($this->clock, str_repeat('synthetic-key-', 4));
        $target = SelectionTarget::personal(
            Identity::create(),
            Identity::create(),
            'original:1',
            Identity::create(),
            PlacementPath::fromString((string) Identity::create()),
        );
        $this->key = OccurrenceOrderKey::create(
            OccurrenceTime::utc('9998-01-01 00:00:00.000001', null),
            $target,
            new ViewerOrder(new DateTimeZone('UTC')),
        );
    }
}
