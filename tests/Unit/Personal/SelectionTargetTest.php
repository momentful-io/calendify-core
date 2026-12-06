<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Personal;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SelectionTargetTest extends TestCase
{
    private const PUBLICATION = '8afde399-e365-50b3-b054-a734ebb356b4';
    private const SERIES = '9b6449db-6934-553f-bc03-f50a238ace8c';
    private const RUN = 'c39ed4de-91ea-5bb0-9833-4991eccf291f';

    /** @return iterable<string, array{string}> */
    public static function invalidPaths(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => [strtoupper(self::PUBLICATION)];
        yield 'empty segment' => [self::PUBLICATION . '//' . self::SERIES];
        yield 'label' => ['placement-a'];
        yield 'escaped slash' => [self::PUBLICATION . '%2F' . self::SERIES];
        yield 'ninth segment' => [implode('/', array_fill(0, 9, self::PUBLICATION))];
    }

    public function testCanonicalTuplesMatchIndependentPythonFixtures(): void
    {
        $publication = Identity::fromString(self::PUBLICATION);
        $series = Identity::fromString(self::SERIES);
        self::assertSame(
            '20ad97370830c209784d9a638d2b66e534ea187145b13eb1ab00379c87a9c259',
            bin2hex(SelectionTarget::publication($publication)->digest()),
        );
        self::assertSame(
            'eb4ccd3a2baa6d69e65f6680b4046bd20b6c752bcecf61ad2e346c0809894e8b',
            bin2hex(SelectionTarget::occurrence($publication, $series, '2026-06-03')->digest()),
        );
        $path = PlacementPath::fromString(self::PUBLICATION . '/' . self::SERIES);
        $target = SelectionTarget::personal(
            $publication,
            $series,
            'relative:0',
            Identity::fromString(self::RUN),
            $path,
        );
        self::assertSame(
            '74fdeadfadad45880f24ee9727732e7a17df6400923997974f1780b7851fbc27',
            bin2hex($target->digest()),
        );
    }

    public function testSameDigestDoesNotExcuseDifferentPublicationTuple(): void
    {
        $series = Identity::fromString(self::SERIES);
        $first = SelectionTarget::occurrence(Identity::fromString(self::PUBLICATION), $series, '2026-06-03');
        $other = SelectionTarget::occurrence(Identity::fromString(self::RUN), $series, '2026-06-03');
        self::assertSame($first->digest(), $other->digest());
        self::assertFalse($first->sameAs($other));
        self::assertTrue(
            $first->sameAs(SelectionTarget::occurrence(Identity::fromString(self::PUBLICATION), $series, '2026-06-03')),
        );
    }

    public function testEightSegmentsRoundTripAndDifferentPathsRemainDifferent(): void
    {
        $text = implode('/', array_fill(0, 8, self::PUBLICATION));
        $path = PlacementPath::fromString($text);
        self::assertSame(295, \strlen((string) $path));
        self::assertCount(8, $path->segments);
        self::assertSame($text, (string) $path);
        $first = SelectionTarget::personal(
            Identity::fromString(self::PUBLICATION),
            Identity::fromString(self::SERIES),
            'relative:0',
            Identity::fromString(self::RUN),
            $path,
        );
        $second = SelectionTarget::personal(
            Identity::fromString(self::PUBLICATION),
            Identity::fromString(self::SERIES),
            'relative:0',
            Identity::fromString(self::RUN),
            PlacementPath::fromString(self::SERIES),
        );
        self::assertNotSame($first->digest(), $second->digest());
    }

    public function testTransportTupleParsingPreservesTheExistingCanonicalIdentities(): void
    {
        $target = SelectionTarget::fromFields(
            self::PUBLICATION,
            self::SERIES,
            'relative:0',
            self::RUN,
            self::PUBLICATION . '/' . self::SERIES,
        );
        self::assertSame('74fdeadfadad45880f24ee9727732e7a17df6400923997974f1780b7851fbc27', $target->key());
        self::assertSame([self::RUN, self::PUBLICATION . '/' . self::SERIES, self::SERIES, 'relative:0'],
            $target->tuple());
        $this->expectExceptionMessage('selection.invalid_target');
        SelectionTarget::fromFields(self::PUBLICATION, originalKey: 'unit');
    }

    #[DataProvider('invalidPaths')]
    public function testRejectsInvalidPaths(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        PlacementPath::fromString($value);
    }
}
