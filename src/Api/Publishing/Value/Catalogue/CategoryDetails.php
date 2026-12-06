<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Catalogue;

use Calendify\Core\Api\Exception\InvalidInput;

/** Authored category vocabulary; UUID identity is independent of its value key or labels. */
final readonly class CategoryDetails
{
    /** @var array<string,string> */
    public array $labels;

    /** @param array<array-key,mixed> $labels */
    public function __construct(public string $key, public string $label, array $labels = [])
    {
        if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{0,95}\z/', $key) || '' === trim($label) || !$this->text($label)
            || \count($labels) > 32) {
            throw new InvalidInput('category.invalid_details');
        }
        $this->labels = $this->localized($labels);
    }

    private function text(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= 255
            && !preg_match(
                '/[\x00-\x1f\x7f]/',
                $value,
            );
    }

    /** @param array<array-key,mixed> $labels
     * @return array<string,string>
     */
    private function localized(array $labels): array
    {
        $validated = [];
        foreach ($labels as $locale => $value) {
            if (!\is_string($locale) || \strlen($locale) > 35
                || !preg_match(
                    '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/',
                    $locale,
                )
                || !\is_string($value)
                || !$this->text($value)) {
                throw new InvalidInput('category.invalid_details');
            }
            $validated[$locale] = $value;
        }
        ksort($validated);

        return $validated;
    }

    public function payload(): string
    {
        return json_encode([
            'schema' => 'urn:calendify:payload:facet-category:1',
            'data' => ['label' => $this->label, 'labels' => (object) $this->labels],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /** Requested/base labels fall back to the untagged default; explicit empty stays empty. */
    public function labelFor(string $locale): string
    {
        $labels = array_change_key_case($this->labels, CASE_LOWER);
        foreach (array_unique([strtolower($locale), strtolower(explode('-', $locale)[0])]) as $language) {
            if (\array_key_exists($language, $labels)) {
                return $labels[$language];
            }
        }

        return $this->label;
    }
}
