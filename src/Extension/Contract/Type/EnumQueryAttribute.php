<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

use Calendify\Core\Api\Exception\InvalidInput;

/** One namespaced equality predicate on an owned, nontranslated data property. No client SQL/path. */
final readonly class EnumQueryAttribute
{
    /** @var non-empty-list<string> */
    public array $values;

    /** @param array<array-key,mixed> $values */
    public function __construct(public string $key, public string $property, array $values)
    {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{2,127}\z/', $key)
            || !preg_match(
                '/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/',
                $property,
            )
            || !array_is_list($values)
            || [] === $values
            || \count($values) > 64) {
            throw new InvalidInput('type.invalid_query_attribute');
        }
        $validated = [];
        foreach ($values as $value) {
            if (!self::validValue($value)) {
                throw new InvalidInput('type.invalid_query_attribute');
            }
            $validated[] = $value;
        }
        sort($validated, SORT_STRING);
        $this->values = array_values(array_unique($validated));
    }

    /** @phpstan-assert-if-true non-empty-string $value */
    private static function validValue(mixed $value): bool
    {
        return \is_string($value) && '' !== $value && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 64
            && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }

    public function accepts(string $value): bool
    {
        return \in_array($value, $this->values, true);
    }

    /** Stable declaration witness; enum ordering never changes equality semantics.
     * @return array{string,string,non-empty-list<string>}
     */
    public function context(): array
    {
        return [$this->key, $this->property, $this->values];
    }
}
