<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Paging;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeImmutable;
use DateTimeZone;

/** Optional descending rank, then exact viewer-start/civil-date/full-identity order. */
final readonly class OccurrenceOrderKey
{
    private function __construct(
        private int $seconds,
        private int $microseconds,
        private string $date,
        private string $digest,
        private SelectionTarget $target,
        private int|string $rank = 0,
    ) {}

    public static function create(OccurrenceTime $time, SelectionTarget $target, ViewerOrder $order): self
    {
        [$seconds, $microseconds, $date] = $order->key($time);

        return new self($seconds, $microseconds, $date, bin2hex($target->digest()), $target);
    }

    public function key(): string
    {
        return $this->digest;
    }

    /** @param array<array-key, mixed> $position Authenticated cursor data, still structurally validated */
    public static function fromPosition(array $position): self
    {
        $names = ['seconds', 'microseconds', 'date', 'key', 'identity', 'rank'];
        if (!\in_array(\count($position), [5, 6], true) || [] !== array_diff(array_keys($position), $names)) {
            throw new InvalidInput('cursor.invalid');
        }
        $seconds = self::field($position, 'seconds');
        $micros = self::field($position, 'microseconds');
        $date = self::field($position, 'date');
        self::timeFields($seconds, $micros, $date);
        $digest = self::field($position, 'key');
        $identity = self::field($position, 'identity');
        $target = self::target($identity);
        if (!preg_match('/\A[0-9a-f]{64}\z/', $digest) || $digest !== bin2hex($target->digest())
            || $identity !== self::identity($target)) {
            throw new InvalidInput('cursor.invalid');
        }

        return new self((int) $seconds, (int) $micros, $date, $digest, $target, self::positionRank($position));
    }

    /** @param array<array-key, mixed> $values */
    private static function field(array $values, string $name): string
    {
        $value = $values[$name] ?? null;
        if (!\is_string($value)) {
            throw new InvalidInput('cursor.invalid');
        }

        return $value;
    }

    private static function timeFields(string $seconds, string $micros, string $date): void
    {
        if (!preg_match('/\A(?:0|-?[1-9][0-9]{0,11})\z/', $seconds) || !preg_match('/\A[0-9]{6}\z/', $micros)) {
            throw new InvalidInput('cursor.invalid');
        }
        $civil = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if (false === $civil || $civil->format('Y-m-d') !== $date) {
            throw new InvalidInput('cursor.invalid');
        }
    }

    private static function target(string $identity): SelectionTarget
    {
        if (\strlen($identity) > 1024) {
            throw new InvalidInput('cursor.invalid');
        }
        $data = json_decode($identity, true, 16, \JSON_THROW_ON_ERROR);
        if (!\is_array($data) || !array_is_list($data) || 2 !== \count($data) || !\is_string($data[0])) {
            throw new InvalidInput('cursor.invalid');
        }
        $publication = Identity::fromString($data[0]);
        $tuple = self::tuple($data[1]);

        return match (\count($tuple)) {
            2 => SelectionTarget::occurrence($publication, Identity::fromString($tuple[0]), $tuple[1]),
            4 => SelectionTarget::personal(
                $publication,
                Identity::fromString($tuple[2]),
                $tuple[3],
                Identity::fromString($tuple[0]),
                PlacementPath::fromString($tuple[1]),
            ),
            default => throw new InvalidInput('cursor.invalid'),
        };
    }

    /** @param array<array-key,mixed> $position */
    private static function positionRank(array $position): int|string
    {
        $rank = array_key_exists('rank', $position) ? $position['rank'] : '0';
        if (\is_string($rank) && str_starts_with($rank, 'native/2:')) {
            NativeScore::value($rank);

            return $rank;
        }
        if (!\is_string($rank) || !preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $rank)
            || (string) (int) $rank !== $rank) {
            throw new InvalidInput('cursor.invalid');
        }

        return (int) $rank;
    }

    public function compare(self $other): int
    {
        if ($this->digest === $other->digest && !$this->target->sameAs($other->target)) {
            throw new OperationFailed('selection.hash_collision');
        }

        return (\is_int($other->rank) && \is_int($this->rank)
            ? $other->rank <=> $this->rank
            : strcmp(
                (string) $other->rank,
                (string) $this->rank,
            ))
            ?: (($this->seconds <=> $other->seconds)
                ?: (($this->microseconds <=> $other->microseconds)
                    ?: (strcmp($this->date, $other->date) ?: strcmp($this->digest, $other->digest))));
    }

    public function withRank(int|string $rank): self
    {
        if (\is_string($rank)) {
            NativeScore::value($rank);
        } elseif ($rank < 0) {
            throw new InvalidInput('reader.invalid_rank');
        }

        return new self($this->seconds, $this->microseconds, $this->date, $this->digest, $this->target, $rank);
    }

    /** @return array<string, string> Cursor fields are strings, preserving exact integers across clients. */
    public function position(): array
    {
        return [
            'seconds' => (string) $this->seconds,
            'microseconds' => str_pad((string) $this->microseconds, 6, '0', \STR_PAD_LEFT),
            'date' => $this->date,
            'key' => $this->digest,
            'identity' => self::identity($this->target),
        ] + (0 === $this->rank ? [] : ['rank' => (string) $this->rank]);
    }

    private static function identity(SelectionTarget $target): string
    {
        return json_encode([(string) $target->publication, $target->tuple()],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /** @return list<string> */
    private static function tuple(mixed $tuple): array
    {
        if (!\is_array($tuple) || !array_is_list($tuple)) {
            throw new InvalidInput('cursor.invalid');
        }
        foreach ($tuple as $value) {
            if (!\is_string($value)) {
                throw new InvalidInput('cursor.invalid');
            }
        }

        return $tuple;
    }
}
