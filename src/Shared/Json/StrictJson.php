<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Json;

use Calendify\Core\Api\Exception\InvalidInput;
use JsonException;
use SensitiveParameter;
use stdClass;

/** PHP decodes grammar; this bounded lexical pass detects lost duplicate keys. */
final readonly class StrictJson
{
    private int $maxBytes;
    /** @var int<2, 128> */
    private int $maxDepth;

    public function __construct(int $maxBytes = 1048576, int $maxDepth = 64)
    {
        if ($maxBytes < 1 || $maxDepth < 2 || $maxDepth > 128) {
            throw new InvalidInput('json.invalid_limits');
        }
        $this->maxBytes = $maxBytes;
        $this->maxDepth = $maxDepth;
    }

    /** Compare validated JSON values independently of database whitespace and object-key ordering.
     * Array order and scalar types remain significant, including an empty object versus an array.
     */
    public function equivalent(#[SensitiveParameter] string $left, #[SensitiveParameter] string $right): bool
    {
        return serialize($this->ordered($this->decode($left))) === serialize($this->ordered($this->decode($right)));
    }

    private function ordered(#[SensitiveParameter] mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map($this->ordered(...), $value);
        }
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, \SORT_STRING);

            return (object) array_map($this->ordered(...), $fields);
        }

        return $value;
    }

    public function decode(#[SensitiveParameter] string $json): mixed
    {
        if (\strlen($json) > $this->maxBytes) {
            throw new InvalidInput('json.too_large');
        }
        try {
            $value = json_decode($json, false, $this->maxDepth, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidInput('json.invalid');
        }
        $this->checkFinite($value);
        $this->checkDuplicateKeys($json);

        return $value;
    }

    private function checkFinite(mixed $value): void
    {
        if (\is_float($value) && !is_finite($value)) {
            throw new InvalidInput('json.nonfinite');
        }
        if (\is_array($value) || $value instanceof stdClass) {
            foreach (\is_array($value) ? $value : get_object_vars($value) as $child) {
                $this->checkFinite($child);
            }
        }
    }

    private function checkDuplicateKeys(#[SensitiveParameter] string $json): void
    {
        /** @var list<array<array-key, true>|null> $stack Object key sets; null denotes an array. */
        $stack = [];
        $length = \strlen($json);
        for ($offset = 0; $offset < $length; ++$offset) {
            $char = $json[$offset];
            if ('{' === $char || '[' === $char) {
                $stack[] = '{' === $char ? [] : null;
            } elseif ('}' === $char || ']' === $char) {
                array_pop($stack);
            } elseif ('"' === $char) {
                [$token, $offset, $isKey] = $this->readStringToken($json, $offset);
                if ($isKey) {
                    $stack[] = $this->rememberKey(array_pop($stack), $token);
                }
            }
        }
    }

    /** @return array{string, int, bool} Token, final byte offset, object-key flag. */
    private function readStringToken(#[SensitiveParameter] string $json, int $offset): array
    {
        if (1 !== preg_match('/\G"(?:[^"\\\\]++|\\\\.)*+"/s', $json, $match, 0, $offset)) {
            throw new InvalidInput('json.invalid');
        }
        $token = $match[0];
        $offset += \strlen($token) - 1;
        $next = $offset + 1;
        $length = \strlen($json);
        while ($next < $length && str_contains(" \t\r\n", $json[$next])) {
            ++$next;
        }

        return [$token, $offset, $next < $length && ':' === $json[$next]];
    }

    /**
     * @param array<array-key, true>|null $keys
     *
     * @return array<array-key, true>
     */
    private function rememberKey(?array $keys, string $token): array
    {
        $key = json_decode($token, true, 2, \JSON_THROW_ON_ERROR);
        if (!\is_string($key) || null === $keys) {
            throw new InvalidInput('json.invalid');
        }
        if (isset($keys[$key])) {
            throw new InvalidInput('json.duplicate_key');
        }
        $keys[$key] = true;

        return $keys;
    }
}
