<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Value\Identity;

/** Captured normalized typed rule columns; no SQL keys, authority or display text. */
final readonly class RuleInput
{
    /** @param array<string, string|null> $fields */
    public function __construct(
        public Identity $content,
        public Identity $series,
        public string $provider,
        public array $fields,
        public string $parameters,
        public ?RuleAnchor $anchor = null,
    ) {}

    public function anchored(?RuleAnchor $anchor): self
    {
        return new self($this->content, $this->series, $this->provider, $this->fields, $this->parameters, $anchor);
    }
}
