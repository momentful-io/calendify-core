<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;

/** Owner-local suppression only; neither publication visibility nor graph authority. */
final readonly class PersonalIgnoreSet
{
    /** @var array<string, true> */
    private array $publications;
    /** @var array<string, list<SelectionTarget>> */
    private array $targets;

    /** @param iterable<SelectionTarget> $ignores */
    public function __construct(iterable $ignores)
    {
        $publications = [];
        $targets = [];
        foreach ($ignores as $target) {
            if (null === $target->series) {
                $key = 'p' . $target->publication;
                $publications[$key] = true;
            } else {
                $targets[$this->key($target)][] = $target;
            }
        }
        $this->publications = $publications;
        $this->targets = $targets;
    }

    private function key(SelectionTarget $target): string
    {
        return 'h' . bin2hex($target->digest());
    }

    public function target(SelectionTarget $target): bool
    {
        if ($this->publication($target->publication)) {
            return true;
        }
        if (null === $target->series) {
            return false;
        }
        foreach ($this->targets[$this->key($target)] ?? [] as $ignored) {
            if ($ignored->sameAs($target)) {
                return true;
            }
        }

        return false;
    }

    public function publication(Identity $publication): bool
    {
        return isset($this->publications['p' . $publication]);
    }
}
