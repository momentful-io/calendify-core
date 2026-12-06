<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

/** An authored person as attached to a currently authorized publication; never a login identity. */
final readonly class Participant
{
    public function __construct(public Person $person, public string $role, public int $position) {}
}
