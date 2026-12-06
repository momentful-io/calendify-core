<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Catalogue;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use SensitiveParameter;

/** Authored editorial person data, never an application account or an email identity. */
final readonly class PersonDetails
{
    /** @var array<string,string> */
    public array $labels;

    /** @param array<array-key,mixed> $labels */
    public function __construct(
        public string $displayName,
        #[SensitiveParameter] public ?string $biography = null,
        public ?string $website = null,
        array $labels = [],
    ) {
        if ('' === trim($displayName) || !$this->validText($displayName, 255, false)
            || !$this->validText(
                $biography,
                10000,
                true,
            )) {
            throw new InvalidInput('person.invalid_details');
        }
        if (null !== $website) {
            new PublicationWebsite($website);
        }
        $this->labels = $this->validateLabels($labels);
    }

    private function validText(?string $value, int $maximum, bool $multiline): bool
    {
        return null === $value
            || (mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= $maximum
                && !preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/', $value));
    }

    /** @param array<array-key,mixed> $labels
     * @return array<string,string>
     */
    private function validateLabels(array $labels): array
    {
        if (\count($labels) > 32) {
            throw new InvalidInput('person.invalid_details');
        }
        $validated = [];
        foreach ($labels as $locale => $label) {
            if (!\is_string($locale) || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)
                || \strlen(
                    $locale,
                ) > 35
                || !\is_string($label)
                || !$this->validText($label, 255, false)) {
                throw new InvalidInput('person.invalid_details');
            }
            $validated[$locale] = $label;
        }
        ksort($validated);

        return $validated;
    }

    public function payload(): string
    {
        $data = ['labels' => (object) $this->labels];
        if (null !== $this->biography) {
            $data['biography'] = $this->biography;
        }
        if (null !== $this->website) {
            $data['website'] = $this->website;
        }

        return json_encode(['schema' => 'urn:calendify:payload:person-details:1', 'data' => (object) $data],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }
}
